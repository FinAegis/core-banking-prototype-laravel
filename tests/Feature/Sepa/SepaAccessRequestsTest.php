<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Models\AuditLog;
use App\Domain\Compliance\Services\GdprService;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaAccessRequest;
use App\Domain\Sepa\Models\SepaCustomerScreeningEvent;
use App\Domain\Sepa\Models\SepaSanctionsReport;
use App\Domain\Sepa\Models\SepaScreeningClearance;
use App\Domain\Sepa\Screening\ScreeningClearances;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaAccessRequests;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Filament\Admin\Resources\SepaAccessRequestResource;
use App\Filament\Admin\Resources\SepaAccessRequestResource\Pages\ListSepaAccessRequests;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Support\LedgerBalances;

/*
 * Step 5b of the sanctions work (legal review of 2026-12-18, point S6): the
 * automatic export leaves out the screening records and says so, and the
 * data protection officer answers a request for them case by case, together
 * with a compliance officer.
 */

beforeEach(function (): void {
    config([
        'cache.default'                           => 'array',
        'sepa.enabled'                            => true,
        'sepa.transport'                          => 'simulator',
        'sepa.participant_bic'                    => 'FINALT21XXX',
        'sepa.bank_code'                          => '12345',
        'sepa.screening.provider'                 => 'simulated',
        'sepa.screening.simulated_names'          => ['SANCTIONED PERSON', 'BLOCKED COMPANY LTD'],
        'compliance-certification.gdpr.dpo_email' => 'dpo@bank.example.test',
    ]);
    Notification::fake();
    $this->dpo = User::factory()->create(['email' => 'dpo@example.test']);
    $this->dpo->assignRole('admin');
    $this->dpo->assignRole('data_protection_officer');
    $this->officer = User::factory()->create(['email' => 'officer@example.test']);
    $this->officer->assignRole('admin');
    $this->officer->assignRole('compliance_officer');
    $this->plainAdmin = User::factory()->create();
    $this->plainAdmin->assignRole('admin');
});

/**
 * A customer confirmed as SANCTIONED PERSON, with the report sent, and a
 * cleared false hit on BLOCKED COMPANY LTD that was never reported.
 */
function accCustomer(): User
{
    $officer = User::query()->where('email', 'officer@example.test')->firstOrFail();
    $user = User::factory()->create(['name' => 'Sanctioned Person']);
    app(CustomerScreening::class)->screen($user);
    app(CustomerScreening::class)->decide($user, 'confirmed', $officer, 'Same person as the listed one.');
    expect(Artisan::call('sepa:scan-exceptions'))->toBe(0);
    $report = SepaSanctionsReport::query()->where('user_id', $user->id)->sole();
    $report->forceFill(['reported_at' => now(), 'authority_reference' => 'FNTT-77'])->save();

    SepaScreeningClearance::query()->create([
        'kind'         => ScreeningClearances::CUSTOMER,
        'subject_key'  => ScreeningClearances::customerKey($user, 'Blocked Company', null),
        'subject_name' => 'Blocked Company',
        'entity_key'   => 'simulated:other-entry',
        'matched_name' => 'BLOCKED COMPANY LTD',
        'reason'       => 'A different company with a similar name.',
        'user_id'      => $user->id,
    ]);
    SepaCustomerScreeningEvent::record($user, 'cleared', ['entity_key' => 'simulated:other-entry', 'matched_name' => 'BLOCKED COMPANY LTD', 'list_name' => 'Simulated list']);

    return $user;
}

function accDecided(User $dpo, User $officer, User $customer, string $outcome): SepaAccessRequest
{
    $requests = app(SepaAccessRequests::class);
    $request = $requests->open($dpo, $customer, now()->toDateString(), 'Asked by email.');
    $requests->propose($request, $dpo, $outcome, 'Decided under the Law on the Prevention of Money Laundering, Article 24(4), for the reported case.');
    $requests->agree($request, $officer, 'Agreed.');

    return $request->refresh();
}

describe('the automatic export', function (): void {
    it('says that the screening records are not included and where to ask for them', function (): void {
        $export = app(GdprService::class)->exportUserData(accCustomer());

        expect($export['not_included'] ?? null)->toBe([
            'This export does not include the records we keep to check customers against sanctions lists.',
            'To ask for them, write to our data protection officer at dpo@bank.example.test.',
            'We decide each such request separately.',
        ]);
    });

    it('says nothing about it while SEPA is off', function (): void {
        $customer = accCustomer();
        config(['sepa.enabled' => false]);

        expect(app(GdprService::class)->exportUserData($customer))->not->toHaveKey('not_included');
    });
});

describe('an access request', function (): void {
    it('is opened only by the data protection officer, once at a time for a customer', function (): void {
        $customer = accCustomer();
        $requests = app(SepaAccessRequests::class);

        expect(fn () => $requests->open($this->officer, $customer, now()->toDateString(), null))
            ->toThrow(SepaOperatorRefused::class, 'data protection officer');

        $request = $requests->open($this->dpo, $customer, now()->toDateString(), 'Asked by email.');
        expect($request->status)->toBe(SepaAccessRequest::OPEN)
            ->and(fn () => $requests->open($this->dpo, $customer, now()->toDateString(), null))->toThrow(SepaOperatorRefused::class, 'already open')
            ->and(AuditLog::query()->where('action', 'sepa.access_request_opened')->count())->toBe(1);
    });

    it('gives the officers every screening record of the customer for review, and marks what was reported', function (): void {
        $customer = accCustomer();
        $request = app(SepaAccessRequests::class)->open($this->dpo, $customer, now()->toDateString(), null);

        $review = json_decode(app(SepaAccessRequests::class)->reviewCopy($request, $this->officer), true);

        expect($review['screening']['status'])->toBe('hit')
            ->and($review['cases'])->toHaveCount(1)
            ->and($review['cases'][0]['report_to_the_authority'])->toBe('sent')
            ->and($review['clearances'])->toHaveCount(1)
            ->and($review['clearances'][0]['report_to_the_authority'])->toBeNull()
            ->and(collect($review['history'])->pluck('report_to_the_authority')->unique()->sort()->values()->all())->toBe([null, 'sent'])
            ->and(fn () => app(SepaAccessRequests::class)->reviewCopy($request, $this->plainAdmin))->toThrow(SepaOperatorRefused::class)
            ->and(AuditLog::query()->where('action', 'sepa.access_review_downloaded')->count())->toBe(1);
    });

    it('is decided by the data protection officer and a compliance officer, who are two different people', function (): void {
        $customer = accCustomer();
        $both = User::factory()->create();
        $both->assignRole('admin');
        $both->assignRole('data_protection_officer');
        $both->assignRole('compliance_officer');
        $requests = app(SepaAccessRequests::class);
        $request = $requests->open($both, $customer, now()->toDateString(), null);

        expect(fn () => $requests->propose($request, $both, SepaAccessRequest::SHOW_ALL, ' '))->toThrow(SepaOperatorRefused::class, 'note');
        $requests->propose($request, $both, SepaAccessRequest::SHOW_ALL, 'Nothing was reported for this customer.');

        expect(fn () => $requests->agree($request, $both, ''))->toThrow(SepaOperatorRefused::class, 'another person')
            ->and(fn () => $requests->agree($request, $this->plainAdmin, ''))->toThrow(SepaOperatorRefused::class, 'compliance officer');

        $requests->sendBack($request, $this->officer, 'One case was reported to the Service.');
        expect($request->refresh()->status)->toBe(SepaAccessRequest::OPEN)
            ->and($request->return_note)->toBe('One case was reported to the Service.');

        $requests->propose($request, $both, SepaAccessRequest::SHOW_UNREPORTED, 'The reported case is withheld under Article 24(4).');
        $requests->agree($request, $this->officer, '');

        expect($request->refresh()->status)->toBe(SepaAccessRequest::DECIDED)
            ->and($request->outcome)->toBe(SepaAccessRequest::SHOW_UNREPORTED)
            ->and($request->decided_by)->toBe($this->officer->id)
            ->and(AuditLog::query()->where('action', 'sepa.access_request_decided')->count())->toBe(1);
    });

    it('gives the customer copy only after the decision, and only what it allows', function (): void {
        $customer = accCustomer();
        $requests = app(SepaAccessRequests::class);

        $open = $requests->open($this->dpo, $customer, now()->toDateString(), null);
        expect(fn () => $requests->customerCopy($open, $this->dpo))->toThrow(SepaOperatorRefused::class, 'decided');
        $requests->propose($open, $this->dpo, SepaAccessRequest::SHOW_ALL, 'Everything can be shown.');
        $requests->agree($open, $this->officer, '');
        $all = json_decode($requests->customerCopy($open->refresh(), $this->dpo), true);
        expect($all['cases'])->toHaveCount(1)
            ->and($all['clearances'])->toHaveCount(1)
            ->and($all['screening']['status'])->toBe('confirmed as the listed person')
            ->and($all['screening']['name_checked'])->toBe('the name on your account')
            ->and(json_encode($all))->not->toContain('report_to_the_authority')
            ->and(json_encode($all))->not->toContain('FNTT-77')
            ->and(json_encode($all))->not->toContain('list_entry')
            ->and(json_encode($all))->not->toContain('simulated:')
            ->and(fn () => $requests->customerCopy($open, $this->officer))->toThrow(SepaOperatorRefused::class, 'data protection officer');

        $part = json_decode($requests->customerCopy(accDecided($this->dpo, $this->officer, $customer, SepaAccessRequest::SHOW_UNREPORTED), $this->dpo), true);
        expect($part['cases'])->toBe([])
            ->and($part['screening'])->toBeNull()
            ->and($part['clearances'])->toHaveCount(1)
            ->and(collect($part['history'])->pluck('matched_name')->unique()->values()->all())->toBe(['BLOCKED COMPANY LTD']);

        $none = accDecided($this->dpo, $this->officer, $customer, SepaAccessRequest::SHOW_NONE);
        expect(fn () => $requests->customerCopy($none, $this->dpo))->toThrow(SepaOperatorRefused::class, 'nothing')
            ->and(AuditLog::query()->where('action', 'sepa.access_copy_downloaded')->count())->toBe(2);
    });

    it('withholds the freeze and every case tied to a report, also a report on money that arrived for the customer', function (): void {
        $user = User::factory()->create(['name' => 'Sanctioned Person']);
        $account = Account::factory()->create(['user_uuid' => $user->uuid]);
        LedgerBalances::seed($account->uuid, 'EUR', 10000);
        app(CustomerScreening::class)->screen($user);
        app(CustomerScreening::class)->decide($user, 'confirmed', $this->officer, 'Same person as the listed one.');
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        app(SimulatorTransport::class)->deliverIncoming('Some Payer', Iban::fromString('DE89370400440532013000'), app(IbanAllocator::class)->forAccount($account), '30.00', null, SepaScheme::Sct);
        app(SimulatorTransport::class)->runCycle();
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        // One report was sent, on the money that arrived. The task of the
        // customer hit was closed without a report of its own.
        SepaSanctionsReport::query()->where('kind', SepaSanctionsReport::KIND_CUSTOMER_HIT)->update(['status' => SepaSanctionsReport::NOT_NEEDED]);
        SepaSanctionsReport::query()->where('kind', SepaSanctionsReport::KIND_FROZEN_CREDIT)->update(['status' => SepaSanctionsReport::REPORTED, 'reported_at' => now()]);

        $copy = json_decode(app(SepaAccessRequests::class)->customerCopy(accDecided($this->dpo, $this->officer, $user, SepaAccessRequest::SHOW_UNREPORTED), $this->dpo), true);

        expect($copy['screening'])->toBeNull()
            ->and($copy['cases'])->toBe([])
            ->and($copy['history'])->toBe([]);
    });

    it('gives the copy that the two officers agreed to, and refuses to agree when the records changed', function (): void {
        $customer = accCustomer();
        $request = accDecided($this->dpo, $this->officer, $customer, SepaAccessRequest::SHOW_ALL);
        $newClearance = fn () => SepaScreeningClearance::query()->create([
            'kind'         => ScreeningClearances::CUSTOMER,
            'subject_key'  => ScreeningClearances::customerKey($customer, 'Other Name', null),
            'subject_name' => 'Other Name',
            'entity_key'   => 'simulated:third-entry',
            'matched_name' => 'OTHER NAME',
            'reason'       => 'Another person.',
            'user_id'      => $customer->id,
        ]);
        $newClearance();

        $copy = json_decode(app(SepaAccessRequests::class)->customerCopy($request->refresh(), $this->dpo), true);
        expect($copy['clearances'])->toHaveCount(1);

        $requests = app(SepaAccessRequests::class);
        $second = $requests->open($this->dpo, $customer, now()->toDateString(), null);
        $requests->propose($second, $this->dpo, SepaAccessRequest::SHOW_ALL, 'Everything can be shown.');
        $newClearance();

        expect(fn () => $requests->agree($second->refresh(), $this->officer, ''))->toThrow(SepaOperatorRefused::class, 'changed');
    });

    it('does not show a check that is not decided yet', function (): void {
        $customer = User::factory()->create(['name' => 'Sanctioned Person']);
        app(CustomerScreening::class)->screen($customer);
        $requests = app(SepaAccessRequests::class);
        $request = $requests->open($this->dpo, $customer, now()->toDateString(), null);

        expect(fn () => $requests->propose($request, $this->dpo, SepaAccessRequest::SHOW_ALL, 'Everything.'))->toThrow(SepaOperatorRefused::class, 'not decided yet');

        $requests->propose($request, $this->dpo, SepaAccessRequest::SHOW_NONE, 'The check is still open.');
        expect($request->refresh()->status)->toBe(SepaAccessRequest::PROPOSED);
    });

    it('lets the operator take the data protection officer role away again', function (): void {
        $this->artisan('user:demote', ['email' => 'dpo@example.test', '--role' => 'data_protection_officer'])->assertSuccessful();

        expect($this->dpo->refresh()->hasRole('data_protection_officer'))->toBeFalse();
    });

    it('keeps its record after the customer is erased', function (): void {
        $customer = accCustomer();
        $request = accDecided($this->dpo, $this->officer, $customer, SepaAccessRequest::SHOW_ALL);

        app(GdprService::class)->deleteUserData($customer);

        expect(SepaAccessRequest::query()->whereKey($request->id)->exists())->toBeTrue();
    });
});

describe('the admin page', function (): void {
    beforeEach(function (): void {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setServingStatus(true);
    });

    it('is open only to the data protection officer and the compliance officer', function (): void {
        $this->actingAs($this->plainAdmin);
        expect(SepaAccessRequestResource::canAccess())->toBeFalse();

        $this->actingAs($this->dpo);
        expect(SepaAccessRequestResource::canAccess())->toBeTrue();

        $this->actingAs($this->officer);
        expect(SepaAccessRequestResource::canAccess())->toBeTrue()
            ->and(Role::query()->where('name', 'data_protection_officer')->exists())->toBeTrue();
    });

    it('takes a request from opening to the decision', function (): void {
        $customer = accCustomer();

        $this->actingAs($this->dpo);
        Livewire::test(ListSepaAccessRequests::class)
            ->callAction('open', data: ['customer_email' => $customer->email, 'received_on' => now()->toDateString(), 'note' => 'Asked by email.'])
            ->assertHasNoActionErrors();
        $request = SepaAccessRequest::query()->sole();

        Livewire::test(ListSepaAccessRequests::class)
            ->callTableAction('propose', $request, data: ['outcome' => SepaAccessRequest::SHOW_UNREPORTED, 'note' => 'The reported case is withheld.'])
            ->assertHasNoTableActionErrors();

        $request->refresh();
        $this->actingAs($this->officer);
        Livewire::test(ListSepaAccessRequests::class)
            ->assertTableActionHidden('propose', $request)
            ->callTableAction('agree', $request, data: ['note' => ''])
            ->assertHasNoTableActionErrors();

        expect($request->refresh()->status)->toBe(SepaAccessRequest::DECIDED);
    });
});

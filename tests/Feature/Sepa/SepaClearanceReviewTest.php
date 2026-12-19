<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaApproval;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaSanctionsName;
use App\Domain\Sepa\Models\SepaScreeningClearance;
use App\Domain\Sepa\Screening\EuSanctionsListImporter;
use App\Domain\Sepa\Screening\ScreeningClearances;
use App\Domain\Sepa\Services\ClearanceReview;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaApprovals;
use App\Models\User;

/*
 * Step 3b of the sanctions work (legal review of 2026-12-18, point M7): a
 * clearance keeps a fingerprint of its list entry. A changed entry, or a
 * review older than a year, suspends it and opens a case. Renewing it needs
 * the second approval.
 */

beforeEach(function (): void {
    config([
        'cache.default'                   => 'array',
        'sepa.enabled'                    => true,
        'sepa.transport'                  => 'simulator',
        'sepa.participant_bic'            => 'FINALT21XXX',
        'sepa.bank_code'                  => '12345',
        'sepa.screening.provider'         => 'eu',
        'sepa.screening.simulated_names'  => ['SANCTIONED PERSON'],
        'sepa.screening.eu.min_entities'  => 1,
        'sepa.screening.eu.max_age_hours' => 48,
    ]);
    $this->maker = User::factory()->create(['email' => 'maker@example.test']);
    $this->maker->assignRole('admin');
    $this->checker = User::factory()->create();
    $this->checker->assignRole('admin');
    $this->checker->assignRole('compliance_officer');
});

function clrCustomer(string $name): User
{
    $user = User::factory()->create(['name' => $name]);
    app(IbanAllocator::class)->forAccount(Account::factory()->create(['user_uuid' => $user->uuid]));

    return $user;
}

/** The EU sample with another file id and an optional change. */
function clrList(string $fileId, ?callable $change = null): string
{
    $xml = (string) file_get_contents(base_path('tests/Fixtures/sepa/eu-fsf-sample.xml'));
    $xml = str_replace('globalFileId="900001"', 'globalFileId="' . $fileId . '"', $xml);
    if ($change !== null) {
        $xml = (string) $change($xml);
    }
    $path = (string) tempnam(sys_get_temp_dir(), 'clr');
    file_put_contents($path, $xml);

    return $path;
}

/** A customer whose hit on eu:9001 an operator cleared. */
function clrClearedCustomer(User $operator): User
{
    app(EuSanctionsListImporter::class)->importFile(clrList('900001'));
    $user = clrCustomer('Ivan Testovich Petrenko');
    app(CustomerScreening::class)->screen($user);
    app(CustomerScreening::class)->decide($user, 'cleared', $operator, 'Born 1990, the listed person in 1970.');
    expect(app(CustomerScreening::class)->status($user))->toBe(CustomerScreening::CLEAR);

    return $user;
}

it('stores the date of the last amendment of each list entry', function (): void {
    app(EuSanctionsListImporter::class)->importFile(clrList('900001', fn (string $xml): string => (string) preg_replace('/publicationDate="2026-01-01"/', 'publicationDate="2026-03-15"', $xml, 1)));

    expect(SepaSanctionsName::query()->where('entity_id', '9001')->pluck('amended_on')->map(fn ($date): string => (string) $date?->toDateString())->unique()->all())->toBe(['2026-03-15'])
        ->and(SepaSanctionsName::query()->where('entity_id', '9002')->value('amended_on')?->toDateString())->toBe('2026-01-01');
});

it('stores a fingerprint and a review date with a new clearance', function (): void {
    clrClearedCustomer($this->maker);

    $clearance = SepaScreeningClearance::query()->sole();
    expect($clearance->entity_fingerprint)->toHaveLength(64)
        ->and($clearance->review_due_at?->toDateString())->toBe(now()->addMonths(12)->toDateString())
        ->and($clearance->suspended_at)->toBeNull();
});

it('suspends the clearance when the list entry changes, screens the customer again and opens a case', function (callable $change): void {
    $user = clrClearedCustomer($this->maker);

    $this->artisan('sepa:sanctions-import', ['--file' => clrList('900002', $change)])->assertSuccessful();

    $clearance = SepaScreeningClearance::query()->sole();
    expect($clearance->suspended_at)->not->toBeNull()
        ->and($clearance->suspension_reason)->toBe('list_entry_changed')
        ->and(app(ScreeningClearances::class)->keysFor($clearance->subject_key))->toBe([])
        ->and(app(CustomerScreening::class)->status($user))->toBe(CustomerScreening::BLOCKED)
        ->and(SepaException::query()->where('type', 'clearance_suspended')->where('status', SepaException::OPEN)->count())->toBe(1);
})->with([
    'a new alias'                  => [fn (string $xml): string => str_replace('wholeName="Vanya"', 'wholeName="Vanyusha"', $xml)],
    'a new birth date'             => [fn (string $xml): string => str_replace('year="1971"', 'year="1972"', $xml)],
    'an amendment'                 => [fn (string $xml): string => (string) preg_replace('/publicationDate="2026-01-01"/', 'publicationDate="2026-06-01"', $xml, 1)],
    'a name that hits more widely' => [fn (string $xml): string => str_replace('wholeName="Vanya" function="" title="" nameLanguage="" strong="false"', 'wholeName="Vanya" function="" title="" nameLanguage="" strong="true"', $xml)],
]);

it('keeps the clearance when only the letter case of a name changes', function (): void {
    $user = clrClearedCustomer($this->maker);

    $this->artisan('sepa:sanctions-import', ['--file' => clrList('900002', fn (string $xml): string => str_replace('wholeName="Vanya"', 'wholeName="VANYA"', $xml))])->assertSuccessful();

    expect(SepaScreeningClearance::query()->sole()->suspended_at)->toBeNull()
        ->and(app(CustomerScreening::class)->status($user))->toBe(CustomerScreening::CLEAR);
});

it('does not suspend the clearances when a list imported before amendment dates were kept is read again', function (): void {
    $user = clrClearedCustomer($this->maker);
    // As before this change: no amendment dates on the list, no fingerprint on the clearance.
    SepaSanctionsName::query()->update(['amended_on' => null]);
    SepaScreeningClearance::query()->update(['entity_fingerprint' => null]);

    $this->artisan('sepa:review-clearances')->assertSuccessful();
    expect(SepaScreeningClearance::query()->sole()->entity_fingerprint)->toBeNull();

    // The same file again: it is read again, so the dates are filled in.
    $this->artisan('sepa:sanctions-import', ['--file' => clrList('900001')])->assertSuccessful();

    $active = App\Domain\Sepa\Models\SepaSanctionsList::active('eu');
    $clearance = SepaScreeningClearance::query()->sole();
    expect(SepaSanctionsName::query()->where('list_id', $active?->id)->whereNull('amended_on')->count())->toBe(0)
        ->and($clearance->suspended_at)->toBeNull()
        ->and($clearance->entity_fingerprint)->toHaveLength(64)
        ->and(app(CustomerScreening::class)->status($user))->toBe(CustomerScreening::CLEAR);
});

it('keeps the version of the entry that hit, so a change before the decision suspends the clearance', function (): void {
    app(EuSanctionsListImporter::class)->importFile(clrList('900001'));
    $user = clrCustomer('Ivan Testovich Petrenko');
    app(CustomerScreening::class)->screen($user);
    $this->artisan('sepa:sanctions-import', ['--file' => clrList('900002', fn (string $xml): string => str_replace('wholeName="Vanya"', 'wholeName="Vanyusha"', $xml))])->assertSuccessful();

    app(CustomerScreening::class)->decide($user, 'cleared', $this->maker, 'Born 1990, the listed person in 1970.');
    $this->artisan('sepa:review-clearances')->assertSuccessful();

    expect(SepaScreeningClearance::query()->sole()->suspension_reason)->toBe('list_entry_changed')
        ->and(app(CustomerScreening::class)->status($user))->toBe(CustomerScreening::BLOCKED);
});

it('clears another party for the version of the entry that hit their payment', function (): void {
    config(['sepa.screening.provider' => 'simulated']);
    $user = clrCustomer('Ona Onaite');
    $account = Account::query()->where('user_uuid', $user->uuid)->firstOrFail();
    Tests\Support\LedgerBalances::seed($account->uuid, 'EUR', 10000);
    $payment = app(App\Domain\Sepa\Services\SepaPaymentService::class)->send($user, new App\Domain\Sepa\DataObjects\OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: 'Sanctioned Person',
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '12.50',
        remittanceInfo: null,
        idempotencyKey: 'clr-held',
        scheme: App\Domain\Sepa\Enums\SepaScheme::Sct,
        payeeCheckAccepted: true,
    ));
    expect($payment->metadata['screening_hit']['fingerprint'] ?? null)->toHaveLength(64);
    $payment->forceFill(['metadata' => ['screening_hit' => ['fingerprint' => str_repeat('a', 64)] + $payment->metadata['screening_hit']] + $payment->metadata])->save();

    app(App\Domain\Sepa\Services\SepaOperatorActions::class)->decide($payment->refresh(), 'sent', $this->maker, 'Another person.');

    expect(SepaScreeningClearance::query()->sole()->entity_fingerprint)->toBe(str_repeat('a', 64));
});

it('keeps the clearance when the list changes elsewhere', function (): void {
    $user = clrClearedCustomer($this->maker);

    $this->artisan('sepa:sanctions-import', ['--file' => clrList('900002', fn (string $xml): string => str_replace('EU.9002.02', 'EU.9002.03', $xml))])->assertSuccessful();

    expect(SepaScreeningClearance::query()->sole()->suspended_at)->toBeNull()
        ->and(app(CustomerScreening::class)->status($user))->toBe(CustomerScreening::CLEAR)
        ->and(SepaException::query()->where('type', 'clearance_suspended')->count())->toBe(0);
});

it('records a fingerprint for an older clearance without suspending it', function (): void {
    clrClearedCustomer($this->maker);
    SepaScreeningClearance::query()->update(['entity_fingerprint' => null]);

    $this->artisan('sepa:review-clearances')->assertSuccessful();

    $clearance = SepaScreeningClearance::query()->sole();
    expect($clearance->entity_fingerprint)->toHaveLength(64)
        ->and($clearance->suspended_at)->toBeNull();
});

it('opens a review case thirty days before the year ends, once, and suspends the clearance after the year', function (): void {
    config(['sepa.screening.provider' => 'simulated']);
    $user = clrCustomer('Sanctioned Person');
    app(CustomerScreening::class)->screen($user);
    app(CustomerScreening::class)->decide($user, 'cleared', $this->maker, 'Another person, born 1990.');

    $this->travel(11)->months();
    $this->travel(1)->days();
    $this->artisan('sepa:review-clearances')->assertSuccessful();
    $this->artisan('sepa:review-clearances')->assertSuccessful();

    expect(SepaException::query()->where('type', 'clearance_review_due')->count())->toBe(1)
        ->and(SepaScreeningClearance::query()->sole()->suspended_at)->toBeNull();

    $this->travel(1)->months();
    $this->artisan('sepa:review-clearances')->assertSuccessful();

    expect(SepaScreeningClearance::query()->sole()->suspension_reason)->toBe('yearly_review')
        ->and(app(CustomerScreening::class)->status($user))->toBe(CustomerScreening::BLOCKED);
});

it('stops a suspended clearance of another party from letting the next payment pass', function (): void {
    config(['sepa.screening.provider' => 'simulated']);
    $clearances = app(ScreeningClearances::class);
    $key = ScreeningClearances::counterpartyKey('DE89370400440532013000', 'Sanctioned Person');
    $clearances->add(ScreeningClearances::COUNTERPARTY, $key, 'Sanctioned Person', 'simulated:SANCTIONED PERSON', 'SANCTIONED PERSON', 'A namesake.', $this->maker);
    expect($clearances->keysFor($key))->toBe(['simulated:SANCTIONED PERSON']);

    $this->travel(13)->months();
    app(ClearanceReview::class)->run();

    expect($clearances->keysFor($key))->toBe([])
        ->and(SepaException::query()->where('type', 'clearance_suspended')->count())->toBe(1);
});

describe('renewing a clearance', function (): void {
    beforeEach(function (): void {
        config(['sepa.four_eyes_required' => true]);
    });

    it('needs a second approval, then lifts the suspension and the customer is clear again', function (): void {
        config(['sepa.four_eyes_required' => false]);
        $user = clrClearedCustomer($this->maker);
        config(['sepa.four_eyes_required' => true]);
        $this->artisan('sepa:sanctions-import', ['--file' => clrList('900002', fn (string $xml): string => str_replace('wholeName="Vanya"', 'wholeName="Vanyusha"', $xml))])->assertSuccessful();
        $clearance = SepaScreeningClearance::query()->sole();

        expect(fn () => app(ScreeningClearances::class)->renew($clearance, $this->checker, 'Directly.'))->toThrow(SepaOperatorRefused::class, 'second approval');

        $approval = app(SepaApprovals::class)->request(SepaApprovals::RENEW_CLEARANCE, $clearance, 'The new alias does not change it: born 1990.', $this->maker, SepaApprovals::VIA_PANEL);
        app(SepaApprovals::class)->approve($approval, $this->checker, 'Agreed.');

        $clearance->refresh();
        expect($clearance->suspended_at)->toBeNull()
            ->and($clearance->reviewed_by)->toBe($this->checker->id)
            ->and($clearance->review_due_at?->toDateString())->toBe(now()->addMonths(12)->toDateString())
            ->and(app(CustomerScreening::class)->status($user))->toBe(CustomerScreening::CLEAR)
            ->and(SepaException::query()->where('type', 'clearance_suspended')->where('status', SepaException::OPEN)->count())->toBe(0)
            ->and(App\Domain\Sepa\Models\SepaCustomerScreeningEvent::query()->where('user_id', $user->id)->where('event', 'cleared')->count())->toBe(2);
    });

    it('is refused when the list entry changed again after the request', function (): void {
        config(['sepa.four_eyes_required' => false]);
        clrClearedCustomer($this->maker);
        config(['sepa.four_eyes_required' => true]);
        $this->artisan('sepa:sanctions-import', ['--file' => clrList('900002', fn (string $xml): string => str_replace('wholeName="Vanya"', 'wholeName="Vanyusha"', $xml))])->assertSuccessful();
        $clearance = SepaScreeningClearance::query()->sole();
        $approval = app(SepaApprovals::class)->request(SepaApprovals::RENEW_CLEARANCE, $clearance, 'Reviewed.', $this->maker, SepaApprovals::VIA_PANEL);
        $this->artisan('sepa:sanctions-import', ['--file' => clrList('900003', fn (string $xml): string => str_replace('wholeName="Vanya"', 'wholeName="Vanechka"', $xml))])->assertSuccessful();

        expect(fn () => app(SepaApprovals::class)->approve($approval, $this->checker, 'Ok.'))->toThrow(SepaOperatorRefused::class, 'changed since');
        expect($clearance->refresh()->suspended_at)->not->toBeNull()
            ->and($approval->refresh()->status)->toBe(SepaApproval::FAILED);
    });

    it('does not close a hit case about another name', function (): void {
        config(['sepa.four_eyes_required' => false]);
        $user = clrClearedCustomer($this->maker);
        $this->artisan('sepa:sanctions-import', ['--file' => clrList('900002', fn (string $xml): string => str_replace('wholeName="Vanya"', 'wholeName="Vanyusha"', $xml))])->assertSuccessful();
        App\Domain\Sepa\Models\SepaCustomerScreening::query()->where('user_id', $user->id)->update(['subject_key' => 'customer:another-name']);

        app(ClearanceReview::class)->renew(SepaScreeningClearance::query()->sole(), $this->checker, 'Reviewed.');

        expect(app(CustomerScreening::class)->status($user))->toBe(CustomerScreening::BLOCKED)
            ->and(SepaException::query()->where('type', 'customer_screening_hit')->where('status', SepaException::OPEN)->count())->toBe(1);
    });

    it('is not asked for while the list entry is off the list', function (): void {
        config(['sepa.four_eyes_required' => false]);
        clrClearedCustomer($this->maker);
        config(['sepa.four_eyes_required' => true]);
        $this->artisan('sepa:sanctions-import', ['--file' => clrList('900002', fn (string $xml): string => (string) preg_replace('/<sanctionEntity [^>]*logicalId="9001".*?<\/sanctionEntity>/s', '', $xml))])->assertSuccessful();

        expect(fn () => app(SepaApprovals::class)->request(SepaApprovals::RENEW_CLEARANCE, SepaScreeningClearance::query()->sole(), 'Reviewed.', $this->maker, SepaApprovals::VIA_PANEL))
            ->toThrow(SepaOperatorRefused::class, 'not on the sanctions list');
    });

    it('is refused when the request does not say which version of the entry was reviewed', function (): void {
        config(['sepa.four_eyes_required' => false]);
        clrClearedCustomer($this->maker);
        config(['sepa.four_eyes_required' => true]);
        $this->artisan('sepa:sanctions-import', ['--file' => clrList('900002', fn (string $xml): string => str_replace('wholeName="Vanya"', 'wholeName="Vanyusha"', $xml))])->assertSuccessful();
        $approval = app(SepaApprovals::class)->request(SepaApprovals::RENEW_CLEARANCE, SepaScreeningClearance::query()->sole(), 'Reviewed.', $this->maker, SepaApprovals::VIA_PANEL);
        $approval->forceFill(['context' => ['fingerprint' => null]])->save();

        expect(fn () => app(SepaApprovals::class)->approve($approval->refresh(), $this->checker, 'Ok.'))->toThrow(SepaOperatorRefused::class, 'changed since');
        expect(SepaScreeningClearance::query()->sole()->suspended_at)->not->toBeNull();
    });

    it('keeps the clearance suspended when the entry changes while it is renewed', function (): void {
        config(['sepa.four_eyes_required' => false]);
        clrClearedCustomer($this->maker);
        $this->artisan('sepa:sanctions-import', ['--file' => clrList('900002', fn (string $xml): string => str_replace('wholeName="Vanya"', 'wholeName="Vanyusha"', $xml))])->assertSuccessful();
        $clearance = SepaScreeningClearance::query()->sole();
        $swap = true;
        SepaScreeningClearance::saving(function () use (&$swap): void {
            if ($swap) {
                $swap = false;
                SepaSanctionsName::query()->where('entity_id', '9001')->update(['amended_on' => '2026-09-09']);
            }
        });

        expect(fn () => app(ClearanceReview::class)->renew($clearance, $this->checker, 'Reviewed.'))->toThrow(SepaOperatorRefused::class, 'changed while');
        expect($clearance->refresh()->suspended_at)->not->toBeNull();
    });

    it('is only requested by sepa:renew-clearance', function (): void {
        config(['sepa.four_eyes_required' => false]);
        clrClearedCustomer($this->maker);
        config(['sepa.four_eyes_required' => true]);
        $clearance = SepaScreeningClearance::query()->sole();

        $this->artisan('sepa:renew-clearance', ['clearance' => $clearance->id, '--note' => 'Reviewed after a year.', '--operator-email' => 'maker@example.test'])
            ->expectsOutputToContain('Confirm the request yourself in the admin panel')
            ->assertSuccessful();

        expect(SepaApproval::query()->sole()->action)->toBe(SepaApprovals::RENEW_CLEARANCE)
            ->and(SepaApproval::query()->sole()->requested_via)->toBe(SepaApprovals::VIA_CONSOLE);
    });
});

it('asks to renew a suspended clearance from its case in the admin panel', function (): void {
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    Filament\Facades\Filament::setServingStatus(true);
    clrClearedCustomer($this->maker);
    config(['sepa.four_eyes_required' => true]);
    $this->artisan('sepa:sanctions-import', ['--file' => clrList('900002', fn (string $xml): string => str_replace('wholeName="Vanya"', 'wholeName="Vanyusha"', $xml))])->assertSuccessful();
    $case = SepaException::query()->where('type', 'clearance_suspended')->sole();
    $this->actingAs($this->maker);

    Livewire\Livewire::test(App\Filament\Admin\Resources\SepaExceptionResource\Pages\ListSepaExceptions::class)
        ->callTableAction('renew_clearance', $case, data: ['note' => 'The new alias changes nothing, born 1990.'])
        ->assertHasNoTableActionErrors()
        ->assertNotified('The renewal waits for a second approval.');

    expect(SepaApproval::query()->sole()->action)->toBe(SepaApprovals::RENEW_CLEARANCE);

    $this->actingAs($this->checker);
    $this->get('/admin/sepa-approvals')->assertOk()->assertSee('Renew a clearance')->assertSee('Clearance of Ivan Testovich Petrenko');
});

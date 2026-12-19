<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Models\SepaApproval;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaApprovals;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Filament\Admin\Resources\SepaApprovalResource\Pages\ListSepaApprovals;
use App\Filament\Admin\Resources\SepaPaymentResource\Pages\ListSepaPayments;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\LedgerBalances;

/*
 * The admin panel side of the second approval (legal review of 2026-12-18,
 * point M8): the Decide action only requests a release, and the SEPA
 * approvals page lets another administrator with the compliance officer
 * role approve or refuse it.
 */

beforeEach(function (): void {
    config([
        'cache.default'                  => 'array',
        'sepa.enabled'                   => true,
        'sepa.transport'                 => 'simulator',
        'sepa.participant_bic'           => 'FINALT21XXX',
        'sepa.bank_code'                 => '12345',
        'sepa.screening.provider'        => 'simulated',
        'sepa.screening.simulated_names' => ['SANCTIONED PERSON'],
        'sepa.four_eyes_required'        => true,
    ]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setServingStatus(true);
    $this->maker = User::factory()->create(['name' => 'Maker Admin']);
    $this->maker->assignRole('admin');
    $this->checker = User::factory()->create(['name' => 'Checker Admin']);
    $this->checker->assignRole('admin');
    $this->checker->assignRole('compliance_officer');
    $this->customer = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->customer->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);

    $endToEndId = app(SimulatorTransport::class)->deliverIncoming(
        'Sanctioned Person',
        Iban::fromString('DE89370400440532013000'),
        app(IbanAllocator::class)->forAccount($this->account),
        '40.00',
        'Rent',
        SepaScheme::Sct,
    );
    app(SimulatorTransport::class)->runCycle();
    $this->frozen = SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('end_to_end_id', $endToEndId)->firstOrFail();
});

function approvalAdminBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

it('only requests a release from the Decide action', function (): void {
    $this->actingAs($this->maker);

    Livewire::test(ListSepaPayments::class)
        ->callTableAction('decide', $this->frozen, data: ['outcome' => 'credited', 'note' => 'The payer is another person.'])
        ->assertHasNoTableActionErrors()
        ->assertNotified('The decision waits for a second approval.');

    $approval = SepaApproval::query()->sole();
    expect($this->frozen->refresh()->status)->toBe(SepaPaymentStatus::Frozen)
        ->and($approval->requested_by)->toBe($this->maker->id)
        ->and($approval->requested_via)->toBe(SepaApprovals::VIA_PANEL);
});

it('lists the open request and lets a second compliance admin approve it', function (): void {
    $approval = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $this->frozen, 'The payer is another person.', $this->maker, SepaApprovals::VIA_PANEL);
    $this->actingAs($this->checker);

    $this->get('/admin/sepa-approvals')->assertOk()->assertSee('Release frozen money')->assertSee('The payer is another person.')
        ->assertSee('waiting')->assertSee('admin panel')->assertDontSee('>pending<', false);

    Livewire::test(ListSepaApprovals::class)
        ->assertCanSeeTableRecords([$approval])
        ->callTableAction('approve', $approval, data: ['note' => 'Checked the birth dates.'])
        ->assertHasNoTableActionErrors()
        ->assertCanNotSeeTableRecords([$approval]);

    expect($this->frozen->refresh()->status)->toBe(SepaPaymentStatus::Credited)
        ->and(approvalAdminBalance($this->account))->toBe(14000)
        ->and($approval->refresh()->decided_by)->toBe($this->checker->id);
});

it('hides Approve from the requester and from an admin without the compliance role', function (): void {
    $approval = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $this->frozen, 'The payer is another person.', $this->maker, SepaApprovals::VIA_PANEL);
    $plain = User::factory()->create();
    $plain->assignRole('admin');

    $this->actingAs($this->maker);
    Livewire::test(ListSepaApprovals::class)->assertTableActionHidden('approve', $approval)->assertTableActionVisible('reject', $approval);

    $this->actingAs($plain);
    Livewire::test(ListSepaApprovals::class)->assertTableActionHidden('approve', $approval)->assertTableActionHidden('reject', $approval);
});

it('lets the requester withdraw the request, and moves nothing', function (): void {
    $approval = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $this->frozen, 'The payer is another person.', $this->maker, SepaApprovals::VIA_PANEL);
    $this->actingAs($this->maker);

    Livewire::test(ListSepaApprovals::class)
        ->callTableAction('reject', $approval, data: ['note' => 'Withdrawn, more checks first.'])
        ->assertHasNoTableActionErrors();

    expect($approval->refresh()->status)->toBe(SepaApproval::REJECTED)
        ->and($this->frozen->refresh()->status)->toBe(SepaPaymentStatus::Frozen);
});

it('shows the refusal and keeps it on the request when the release is refused at approval', function (): void {
    $approval = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $this->frozen, 'The payer is another person.', $this->maker, SepaApprovals::VIA_PANEL);
    config(['sepa.screening.simulated_names' => ['SANCTIONED PERSON', 'ONA ONAITE']]);
    app(App\Domain\Sepa\Services\CustomerScreening::class)->screen($this->customer);
    $this->actingAs($this->checker);

    Livewire::test(ListSepaApprovals::class)
        ->callTableAction('approve', $approval, data: ['note' => 'Agreed.'])
        ->assertNotified();

    expect($approval->refresh()->status)->toBe(SepaApproval::FAILED)
        ->and($this->frozen->refresh()->status)->toBe(SepaPaymentStatus::Frozen);
});

it('answers 403 while SEPA is off', function (): void {
    config(['sepa.enabled' => false]);
    $this->actingAs($this->checker);

    $this->get('/admin/sepa-approvals')->assertForbidden();
});

it('lets the requester confirm a command line request, and only then shows Approve', function (): void {
    $approval = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $this->frozen, 'The payer is another person.', $this->maker, SepaApprovals::VIA_CONSOLE);

    $this->actingAs($this->checker);
    Livewire::test(ListSepaApprovals::class)->assertTableActionHidden('approve', $approval)->assertTableActionHidden('confirm', $approval);

    $this->actingAs($this->maker);
    Livewire::test(ListSepaApprovals::class)
        ->callTableAction('confirm', $approval)
        ->assertHasNoTableActionErrors();
    expect($approval->refresh()->confirmed_at)->not->toBeNull();

    $this->actingAs($this->checker);
    Livewire::test(ListSepaApprovals::class)->assertTableActionVisible('approve', $approval);
});

it('shows an approval that stopped halfway and lets a compliance admin close it', function (): void {
    $approval = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $this->frozen, 'The payer is another person.', $this->maker, SepaApprovals::VIA_PANEL);
    SepaApproval::query()->whereKey($approval->id)->update(['status' => SepaApproval::EXECUTING, 'decided_by' => $this->checker->id]);
    $approval->refresh();
    $this->travel(16)->minutes();
    $this->actingAs($this->checker);

    Livewire::test(ListSepaApprovals::class)
        ->assertCanSeeTableRecords([$approval])
        ->callTableAction('close_unfinished', $approval, data: ['note' => 'The payment is still frozen.'])
        ->assertHasNoTableActionErrors();

    expect($approval->refresh()->status)->toBe(SepaApproval::FAILED);
});

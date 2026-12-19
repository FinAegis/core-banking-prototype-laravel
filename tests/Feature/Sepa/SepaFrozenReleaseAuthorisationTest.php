<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Models\AuditLog;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaApproval;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SepaSanctionsReport;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SanctionsReportPack;
use App\Domain\Sepa\Services\SanctionsReports;
use App\Domain\Sepa\Services\SepaApprovals;
use App\Domain\Sepa\Services\SepaFreezeDecisions;
use App\Domain\Sepa\Services\SepaOperatorActions;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Filament\Admin\Resources\SepaApprovalResource\Pages\ListSepaApprovals;
use App\Filament\Admin\Resources\SepaPaymentResource\Pages\ListSepaPayments;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\LedgerBalances;

/*
 * Step 4b of the sanctions work (legal review of 2026-12-18, point M4):
 * money whose freeze was confirmed as a true match is released only with the
 * number of the authorisation from the Financial Crime Investigation
 * Service. The number is kept on the payment and in the audit row.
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
    $this->maker = User::factory()->create(['email' => 'maker@example.test']);
    $this->maker->assignRole('admin');
    $this->checker = User::factory()->create(['email' => 'checker@example.test']);
    $this->checker->assignRole('admin');
    $this->checker->assignRole('compliance_officer');
    $this->customer = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->customer->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
});

function authFrozen(Account $account): SepaPayment
{
    $endToEndId = app(SimulatorTransport::class)->deliverIncoming(
        'Sanctioned Person',
        Iban::fromString('DE89370400440532013000'),
        app(IbanAllocator::class)->forAccount($account),
        '40.00',
        'Rent',
        SepaScheme::Sct,
    );
    app(SimulatorTransport::class)->runCycle();

    $payment = SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('end_to_end_id', $endToEndId)->firstOrFail();
    expect($payment->status)->toBe(SepaPaymentStatus::Frozen);

    return $payment;
}

function authConfirmed(Account $account, User $officer): SepaPayment
{
    $payment = authFrozen($account);
    app(SepaFreezeDecisions::class)->confirm($payment, $officer, 'The payer is the listed person.', SepaFreezeDecisions::NOTICE_SANCTIONS);

    return $payment->refresh();
}

function authBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

describe('a release of money whose freeze was confirmed', function (): void {
    it('is not requested without the number of the authority\'s authorisation', function (): void {
        $payment = authConfirmed($this->account, $this->checker);

        expect(fn () => app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'The authority allowed it.', $this->maker, SepaApprovals::VIA_PANEL))
            ->toThrow(SepaOperatorRefused::class, 'authorisation from the Financial Crime Investigation Service');

        expect(SepaApproval::query()->count())->toBe(0)
            ->and($payment->refresh()->status)->toBe(SepaPaymentStatus::Frozen);
    });

    it('credits the money after the second approval and keeps the number of the authorisation', function (): void {
        $payment = authConfirmed($this->account, $this->checker);

        $approval = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'The authority allowed the rent payment.', $this->maker, SepaApprovals::VIA_PANEL, ' FNTT-2026-17 ');
        expect($approval->context['authorisation'] ?? null)->toBe('FNTT-2026-17');

        app(SepaApprovals::class)->approve($approval, $this->checker, 'I checked the authorisation with the authority.');

        $payment->refresh();
        $audit = AuditLog::query()->where('action', 'sepa.payment_decided')->sole();
        expect($payment->status)->toBe(SepaPaymentStatus::Credited)
            ->and(authBalance($this->account))->toBe(14000)
            ->and($payment->metadata['release_authorisation']['reference'] ?? null)->toBe('FNTT-2026-17')
            ->and($payment->metadata['release_authorisation']['recorded_by'] ?? null)->toBe($this->checker->id)
            ->and(((array) $audit->metadata)['authorisation'] ?? null)->toBe('FNTT-2026-17');
    });

    it('is refused at approval when the request carries no authorisation', function (): void {
        // A request stored before this change, for money whose freeze was
        // confirmed: the approval refuses it and nothing moves.
        $payment = authFrozen($this->account);
        $approval = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'The payer is another person.', $this->maker, SepaApprovals::VIA_PANEL);
        $payment->mergeMetadata(['freeze_decision' => ['notice' => SepaFreezeDecisions::NOTICE_SANCTIONS, 'decided_by' => $this->checker->id, 'decided_at' => now()->toIso8601String()]]);

        expect(fn () => app(SepaApprovals::class)->approve($approval, $this->checker, 'Approved.'))
            ->toThrow(SepaOperatorRefused::class, 'This request has no number of the authority\'s authorisation, so it cannot be approved. Refuse it, and ask again with the number.');

        expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Frozen)
            ->and(authBalance($this->account))->toBe(10000)
            ->and($approval->refresh()->status)->toBe(SepaApproval::FAILED);
    });

    it('needs the number also while the second approval is off', function (): void {
        config(['sepa.four_eyes_required' => false]);
        $payment = authConfirmed($this->account, $this->checker);

        expect(fn () => app(SepaOperatorActions::class)->decide($payment, 'credited', $this->checker, 'Released.'))
            ->toThrow(SepaOperatorRefused::class, 'authorisation from the Financial Crime Investigation Service');
        expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Frozen);

        app(SepaOperatorActions::class)->decide($payment, 'credited', $this->checker, 'Released.', null, 'FNTT-2026-18');

        expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Credited)
            ->and($payment->metadata['release_authorisation']['reference'] ?? null)->toBe('FNTT-2026-18');
    });

    it('refuses a new number while a request with another number waits, so the approver never records the old one', function (): void {
        $payment = authConfirmed($this->account, $this->checker);
        $first = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'Allowed.', $this->maker, SepaApprovals::VIA_PANEL, 'FNTT-2026-71');

        expect(fn () => app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'Allowed.', $this->maker, SepaApprovals::VIA_PANEL, 'FNTT-2026-17'))
            ->toThrow(SepaOperatorRefused::class, 'Withdraw that request under SEPA approvals, then ask again.');

        $again = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'Allowed.', $this->maker, SepaApprovals::VIA_PANEL, 'FNTT-2026-71');
        expect($again->id)->toBe($first->id)
            ->and(SepaApproval::query()->count())->toBe(1);
    });

    it('refuses a number longer than 100 characters', function (): void {
        $payment = authConfirmed($this->account, $this->checker);

        expect(fn () => app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'Allowed.', $this->maker, SepaApprovals::VIA_PANEL, str_repeat('A', 101)))
            ->toThrow(SepaOperatorRefused::class, '100 characters');
    });

    it('takes the number on sepa:decide and refuses the request without it', function (): void {
        $payment = authConfirmed($this->account, $this->checker);

        $this->artisan('sepa:decide', ['payment' => $payment->uuid, 'outcome' => 'credited', '--operator-email' => 'maker@example.test', '--note' => 'Allowed.'])
            ->expectsOutputToContain('authorisation from the Financial Crime Investigation Service')
            ->assertFailed();

        $this->artisan('sepa:decide', ['payment' => $payment->uuid, 'outcome' => 'credited', '--operator-email' => 'maker@example.test', '--note' => 'Allowed.', '--authorisation' => 'FNTT-2026-19'])
            ->assertSuccessful();

        expect(SepaApproval::query()->sole()->context['authorisation'] ?? null)->toBe('FNTT-2026-19');
    });
});

describe('a release whose freeze was not confirmed', function (): void {
    it('needs no authorisation, because the check is still open', function (): void {
        $payment = authFrozen($this->account);

        $approval = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'The payer is another person.', $this->maker, SepaApprovals::VIA_PANEL);
        app(SepaApprovals::class)->approve($approval, $this->checker, 'Checked the birth dates.');

        expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Credited)
            ->and($payment->metadata)->not->toHaveKey('release_authorisation');
    });
});

describe('the admin panel', function (): void {
    beforeEach(function (): void {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setServingStatus(true);
    });

    it('asks for the number in the Decide form of money whose freeze was confirmed', function (): void {
        $payment = authConfirmed($this->account, $this->checker);
        $this->actingAs($this->maker);

        Livewire::test(ListSepaPayments::class)
            ->callTableAction('decide', $payment, data: ['outcome' => 'credited', 'note' => 'The authority allowed it.'])
            ->assertHasTableActionErrors(['authorisation' => 'required']);
        expect(SepaApproval::query()->count())->toBe(0);

        Livewire::test(ListSepaPayments::class)
            ->callTableAction('decide', $payment, data: ['outcome' => 'credited', 'note' => 'The authority allowed it.', 'authorisation' => 'FNTT-2026-20'])
            ->assertHasNoTableActionErrors();
        expect(SepaApproval::query()->sole()->context['authorisation'] ?? null)->toBe('FNTT-2026-20');
    });

    it('shows the number to the administrator who approves', function (): void {
        $payment = authConfirmed($this->account, $this->checker);
        app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'The authority allowed it.', $this->maker, SepaApprovals::VIA_PANEL, 'FNTT-2026-21');
        $this->actingAs($this->checker);

        Livewire::test(ListSepaApprovals::class)
            ->assertSee('The number of the authority\'s authorisation is FNTT-2026-21.');
    });
});

it('names the authorisation in the evidence pack', function (): void {
    $payment = authConfirmed($this->account, $this->checker);
    $approval = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'The authority allowed the rent payment.', $this->maker, SepaApprovals::VIA_PANEL, 'FNTT-2026-22');
    app(SepaApprovals::class)->approve($approval, $this->checker, 'Checked with the authority.');

    app(SanctionsReports::class)->run();
    $report = SepaSanctionsReport::query()->where('sepa_payment_id', $payment->id)->sole();

    expect(app(SanctionsReportPack::class)->build($report, $this->checker))
        ->toContain('It was released under the authority\'s authorisation FNTT-2026-22.');
});

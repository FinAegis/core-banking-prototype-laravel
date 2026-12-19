<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\HeldPaymentDeadlines;
use App\Domain\Sepa\Services\SepaFreezeDecisions;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Filament\Admin\Resources\SepaExceptionResource\Pages\ListSepaExceptions;
use App\Filament\Admin\Resources\SepaPaymentResource\Pages\ListSepaPayments;
use App\Models\User;
use App\Notifications\SepaCheckTakingLonger;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Support\LedgerBalances;

/*
 * Step 3c of the sanctions work (legal review of 2026-12-18, points S1 and
 * S2): no customer text names sanctions while a check is open, a frozen
 * payment confirmed as a true match gets the message the operator chose,
 * and a check that waits too long is escalated and the customer told.
 */

beforeEach(function (): void {
    config([
        'cache.default'                  => 'array',
        'sepa.enabled'                   => true,
        'sepa.transport'                 => 'simulator',
        'sepa.participant_bic'           => 'FINALT21XXX',
        'sepa.bank_code'                 => '12345',
        'sepa.screening.provider'        => 'simulated',
        'sepa.screening.simulated_names' => ['SANCTIONED PERSON', 'BLOCKED COMPANY LTD'],
        'brand.support_email'            => 'help@example.test',
    ]);
    $this->admin = User::factory()->create(['email' => 'operator@example.test']);
    $this->admin->assignRole('admin');
});

/**
 * @return array{0: User, 1: Account}
 */
function ntxCustomer(): array
{
    $user = User::factory()->create(['name' => 'Ona Onaite']);
    $account = Account::factory()->create(['user_uuid' => $user->uuid]);
    LedgerBalances::seed($account->uuid, 'EUR', 10000);

    return [$user, $account];
}

function ntxHeld(User $user, Account $account): SepaPayment
{
    return app(SepaPaymentService::class)->send($user, new OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: 'Sanctioned Person',
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '12.50',
        remittanceInfo: null,
        idempotencyKey: 'ntx-' . bin2hex(random_bytes(4)),
        scheme: SepaScheme::Sct,
        payeeCheckAccepted: true,
    ));
}

function ntxFrozen(User $user): SepaPayment
{
    test()->actingAs($user)->post('/wallet/sepa/other-bank', ['debtor_name' => 'SANCTIONED PERSON', 'amount' => '15.00', 'scheme' => 'sct']);
    app(SimulatorTransport::class)->runCycle();

    $payment = SepaPayment::query()->where('user_id', $user->id)->where('status', SepaPaymentStatus::Frozen->value)->sole();
    expect(SepaException::query()->where('sepa_payment_id', $payment->id)->where('type', 'screening_hit')->where('status', SepaException::OPEN)->count())->toBe(1);

    return $payment;
}

describe('while a check is open', function (): void {
    it('does not name sanctions on the page of a held payment, and gives the usual time and the support address', function (): void {
        [$user, $account] = ntxCustomer();
        $payment = ntxHeld($user, $account);

        $this->actingAs($user)->get('/wallet/sepa/payments/' . $payment->uuid)
            ->assertOk()
            ->assertSee('We are holding this payment for a compliance check.')
            ->assertSee('Most checks finish within three working days.')
            ->assertSee('help@example.test')
            ->assertDontSee('sanctions')
            ->assertDontSee('similar to a name');
    });

    it('does not name sanctions on the page of a frozen payment', function (): void {
        [$user] = ntxCustomer();
        $payment = ntxFrozen($user);

        $this->actingAs($user)->get('/wallet/sepa/payments/' . $payment->uuid)
            ->assertOk()
            ->assertSee('We received this payment and are holding it for a compliance check.')
            ->assertSee('Most checks finish within three working days.')
            ->assertSee('help@example.test')
            ->assertDontSee('sanctions');
    });

    it('says that a stopped payment was stopped for legal reasons', function (string $code): void {
        [$user, $account] = ntxCustomer();
        $payment = ntxHeld($user, $account);
        $payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => $code, 'rejected_at' => now()]);

        $this->actingAs($user)->get('/wallet/sepa/payments/' . $payment->uuid)
            ->assertOk()
            ->assertSee('The payment was stopped for legal reasons.')
            ->assertDontSee('sanctions');
    })->with(['RR04', 'LEGL']);
});

describe('confirming a freeze', function (): void {
    it('closes the case and tells the customer the legal basis and how to ask for an authorisation', function (): void {
        [$user] = ntxCustomer();
        $payment = ntxFrozen($user);

        app(SepaFreezeDecisions::class)->confirm($payment, $this->admin, 'The sender is the listed person. Reported.', SepaFreezeDecisions::NOTICE_SANCTIONS);

        expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Frozen)
            ->and($payment->metadata['freeze_decision']['notice'] ?? null)->toBe('sanctions')
            ->and(SepaException::query()->where('sepa_payment_id', $payment->id)->where('status', SepaException::OPEN)->count())->toBe(0);
        $this->actingAs($user)->get('/wallet/sepa/payments/' . $payment->uuid)
            ->assertSee('This payment is frozen under European Union sanctions law.')
            ->assertSee('Financial Crime Investigation Service')
            ->assertSee('Frozen under sanctions law');
    });

    it('can tell the customer only that the money is held for legal reasons', function (): void {
        [$user] = ntxCustomer();
        $payment = ntxFrozen($user);
        app(SepaFreezeDecisions::class)->confirm($payment, $this->admin, 'Reported, so no reason is given.', SepaFreezeDecisions::NOTICE_LEGAL);

        $this->actingAs($user)->get('/wallet/sepa/payments/' . $payment->uuid)
            ->assertSee('We are holding this payment for legal reasons.')
            ->assertSee('Held for legal reasons')
            ->assertDontSee('sanctions')
            ->assertDontSee('Financial Crime Investigation Service');
    });

    it('changes the message when it is confirmed again', function (): void {
        [$user] = ntxCustomer();
        $payment = ntxFrozen($user);
        app(SepaFreezeDecisions::class)->confirm($payment, $this->admin, 'The sender is the listed person.', SepaFreezeDecisions::NOTICE_SANCTIONS);

        app(SepaFreezeDecisions::class)->confirm($payment->refresh(), $this->admin, 'A report was made since.', SepaFreezeDecisions::NOTICE_LEGAL);

        expect($payment->refresh()->metadata['freeze_decision']['notice'] ?? null)->toBe('legal_reasons');
    });

    it('is refused for a payment that is not frozen', function (): void {
        [$user, $account] = ntxCustomer();
        $payment = ntxHeld($user, $account);

        expect(fn () => app(SepaFreezeDecisions::class)->confirm($payment, $this->admin, 'No.', SepaFreezeDecisions::NOTICE_SANCTIONS))
            ->toThrow(SepaOperatorRefused::class, 'Only frozen incoming money');
    });

    it('is offered in the admin panel and from the command line', function (): void {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setServingStatus(true);
        [$user] = ntxCustomer();
        $first = ntxFrozen($user);
        $this->actingAs($this->admin);

        Livewire::test(ListSepaPayments::class)
            ->callTableAction('confirmFreeze', $first, data: ['notice' => 'sanctions', 'note' => 'The sender is the listed person.'])
            ->assertHasNoTableActionErrors()
            ->assertNotified('The freeze is confirmed.');
        expect($first->refresh()->metadata['freeze_decision']['notice'] ?? null)->toBe('sanctions');

        $this->artisan('sepa:confirm-freeze', ['payment' => $first->uuid, '--notice' => 'legal_reasons', '--note' => 'Reported.', '--operator-email' => 'operator@example.test'])
            ->assertSuccessful();
        expect($first->refresh()->metadata['freeze_decision']['notice'] ?? null)->toBe('legal_reasons');
    });
});

describe('deadlines', function (): void {
    beforeEach(function (): void {
        Notification::fake();
        // Friday 4 December 2026, 10:00.
        $this->travelTo(Carbon::parse('2026-12-04 10:00:00'));
    });

    it('escalates after one working day, not counting the weekend', function (): void {
        [$user, $account] = ntxCustomer();
        ntxHeld($user, $account);

        $this->travelTo(Carbon::parse('2026-12-07 09:59:00'));
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        expect(SepaException::query()->where('type', 'screening_hit')->sole()->details['escalated_at'] ?? null)->toBeNull();

        $this->travelTo(Carbon::parse('2026-12-07 10:01:00'));
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();

        $case = SepaException::query()->where('type', 'screening_hit')->sole();
        expect($case->details['escalated_at'] ?? null)->not->toBeNull()
            ->and(substr_count((string) $case->note, 'more than one working day'))->toBe(1);
        Notification::assertNothingSent();
    });

    it('raises an alert and tells the customer once after three working days', function (): void {
        [$user, $account] = ntxCustomer();
        $payment = ntxHeld($user, $account);

        $this->travelTo(Carbon::parse('2026-12-09 10:01:00'));
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();

        $case = SepaException::query()->where('type', 'screening_hit')->sole();
        expect($case->details['alerted_at'] ?? null)->not->toBeNull()
            ->and($case->details['customer_told_at'] ?? null)->not->toBeNull();
        Notification::assertSentToTimes($user, SepaCheckTakingLonger::class, 1);
        Notification::assertSentTo($user, SepaCheckTakingLonger::class, function (SepaCheckTakingLonger $notice) use ($user): bool {
            $text = implode(' ', $notice->toMail($user)->introLines);

            return ! str_contains(strtolower($text), 'sanction') && str_contains($text, 'taking longer than usual');
        });
        $this->actingAs($user)->get('/wallet/sepa/payments/' . $payment->uuid)->assertSee('The check is taking longer than usual.');
    });

    it('stops counting once a freeze is confirmed', function (): void {
        [$user] = ntxCustomer();
        $payment = ntxFrozen($user);
        app(SepaFreezeDecisions::class)->confirm($payment, $this->admin, 'The sender is the listed person.', SepaFreezeDecisions::NOTICE_SANCTIONS);

        $this->travelTo(Carbon::parse('2026-12-11 10:01:00'));
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();

        Notification::assertNothingSent();
        expect(app(HeldPaymentDeadlines::class)->takingLonger($payment->refresh()))->toBeFalse();
    });

    it('shows the working days a case has been open in the queue', function (): void {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setServingStatus(true);
        [$user, $account] = ntxCustomer();
        ntxHeld($user, $account);
        $case = SepaException::query()->where('type', 'screening_hit')->sole();

        $this->travelTo(Carbon::parse('2026-12-08 11:00:00'));
        $this->actingAs($this->admin);

        Livewire::test(ListSepaExceptions::class)->assertTableColumnStateSet('working_days_open', 2, $case);
    });
});

<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Models\Account;
use App\Domain\ISO20022\ValueObjects\Pacs004;
use App\Domain\Sepa\Contracts\InboundMessageSink;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Models\User;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
});

function sepaReturnSend(User $user, Account $account, string $name = 'Hans Muster'): SepaPayment
{
    return app(SepaPaymentService::class)->send($user, new OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: $name,
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '25.00',
        remittanceInfo: null,
        idempotencyKey: 'ret-k-1',
    ));
}

function sepaReturnBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

function sepaDeliverReturn(SepaPayment $payment, string $amount = '25.00', string $reason = 'AC04'): void
{
    app(InboundMessageSink::class)->handle((new Pacs004(
        messageId: 'RTR' . bin2hex(random_bytes(8)),
        creationDateTime: new DateTimeImmutable(),
        originalMessageId: $payment->message_id,
        originalMessageType: 'pacs.008.001.08',
        originalEndToEndId: $payment->end_to_end_id,
        returnedAmount: $amount,
        returnedCurrency: 'EUR',
        returnReasonCode: $reason,
        returnReasonInfo: 'Account closed',
    ))->toXml());
}

function sepaRefunds(SepaPayment $payment): int
{
    return LedgerPosting::query()->where('reference', "sepa:out:{$payment->uuid}:refund")->count();
}

it('returns a settled payment in the next cycle and gives the money back', function (): void {
    $payment = sepaReturnSend($this->user, $this->account, 'RETURN AC04');

    app(SimulatorTransport::class)->runCycle();
    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Settled)
        ->and(sepaReturnBalance($this->account))->toBe(7500);

    app(SimulatorTransport::class)->runCycle();
    $payment->refresh();
    expect($payment->status)->toBe(SepaPaymentStatus::Returned)
        ->and($payment->reason_code)->toBe('AC04')
        ->and(sepaReturnBalance($this->account))->toBe(10000)
        ->and(sepaRefunds($payment))->toBe(1);

    app(SimulatorTransport::class)->runCycle();
    expect(sepaReturnBalance($this->account))->toBe(10000);
});

it('books one refund when the same return arrives twice', function (): void {
    $payment = sepaReturnSend($this->user, $this->account);
    app(SimulatorTransport::class)->runCycle();

    sepaDeliverReturn($payment);
    sepaDeliverReturn($payment);

    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Returned)
        ->and(sepaReturnBalance($this->account))->toBe(10000)
        ->and(sepaRefunds($payment))->toBe(1);
});

it('books nothing more for a return of a rejected and refunded payment', function (): void {
    $payment = sepaReturnSend($this->user, $this->account, 'REJECT AC04');
    app(SimulatorTransport::class)->runCycle();
    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Rejected)
        ->and(sepaReturnBalance($this->account))->toBe(10000);

    sepaDeliverReturn($payment);

    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Rejected)
        ->and(sepaReturnBalance($this->account))->toBe(10000)
        ->and(sepaRefunds($payment))->toBe(1);
});

it('books nothing and opens one case when a return has another amount', function (): void {
    $payment = sepaReturnSend($this->user, $this->account);
    app(SimulatorTransport::class)->runCycle();

    sepaDeliverReturn($payment, '20.00');
    sepaDeliverReturn($payment, '20.00');

    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Settled)
        ->and(sepaReturnBalance($this->account))->toBe(7500)
        ->and(sepaRefunds($payment))->toBe(0);

    $cases = SepaException::query()->where('sepa_payment_id', $payment->id)->get();
    expect($cases)->toHaveCount(1)
        ->and($cases[0]->type)->toBe('return_amount_mismatch')
        ->and($cases[0]->status)->toBe('open')
        ->and($cases[0]->details['returned_cents'] ?? null)->toBe(2000);
});

it('treats a return as proof of settlement when the acceptance was lost', function (): void {
    $payment = sepaReturnSend($this->user, $this->account);
    expect($payment->status)->toBe(SepaPaymentStatus::Submitted);

    sepaDeliverReturn($payment);

    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Returned)
        ->and(sepaReturnBalance($this->account))->toBe(10000);
});

it('opens one operator case for a return that names a payment we did not send', function (): void {
    $deliver = fn () => app(InboundMessageSink::class)->handle((new Pacs004(
        messageId: 'RTR-UNKNOWN-1',
        creationDateTime: new DateTimeImmutable(),
        originalMessageId: 'MSG-NOT-OURS',
        originalMessageType: 'pacs.008.001.08',
        originalEndToEndId: 'E2E-NOT-OURS',
        returnedAmount: '12.34',
        returnedCurrency: 'EUR',
        returnReasonCode: 'AC04',
        returnReasonInfo: 'Account closed',
    ))->toXml());

    $deliver();
    $deliver();

    $case = SepaException::query()->where('type', 'return_unmatched')->sole();
    expect($case->status)->toBe(SepaException::OPEN)
        ->and($case->sepa_payment_id)->toBeNull()
        ->and($case->details)->toMatchArray([
            'return_message_id'      => 'RTR-UNKNOWN-1',
            'original_message_id'    => 'MSG-NOT-OURS',
            'original_end_to_end_id' => 'E2E-NOT-OURS',
            'returned_cents'         => 1234,
            'reason_code'            => 'AC04',
        ])
        ->and(LedgerPosting::query()->where('reference', 'like', 'sepa:%')->count())->toBe(0);
});

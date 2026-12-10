<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Models\Account;
use App\Domain\ISO20022\ValueObjects\Pacs002;
use App\Domain\Sepa\Contracts\InboundMessageSink;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Models\SepaEvent;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SimulatorMessage;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Models\User;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
    $this->freezeTime();
});

function sepaDeadlineSend(User $user, Account $account, string $name = 'TIMEOUT', SepaScheme $scheme = SepaScheme::SctInst, string $key = 'dl-k-1'): SepaPayment
{
    return app(SepaPaymentService::class)->send($user, new OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: $name,
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '25.00',
        remittanceInfo: null,
        idempotencyKey: $key,
        scheme: $scheme,
    ));
}

function sepaDeadlineBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

function sepaInquiries(): int
{
    return SimulatorMessage::query()->where('direction', 'to_system')->where('message_type', 'pacs.028')->count();
}

/** @return list<string> */
function sepaDeadlineStates(SepaPayment $payment): array
{
    $states = [];
    foreach (SepaEvent::query()->where('aggregate_uuid', $payment->uuid)->orderBy('aggregate_version')->get() as $event) {
        $states[] = (string) $event->event_properties['to'];
    }

    return $states;
}

function sepaStatusAnswer(SepaPayment $payment, string $status, ?string $reason = null): void
{
    $line = ['original_end_to_end_id' => $payment->end_to_end_id, 'status' => $status];
    if ($reason !== null) {
        $line['reason_code'] = $reason;
    }

    app(InboundMessageSink::class)->handle((new Pacs002(
        messageId: 'LATE' . bin2hex(random_bytes(8)),
        creationDateTime: new DateTimeImmutable(),
        originalMessageId: $payment->message_id,
        originalMessageType: 'pacs.008.001.08',
        groupStatus: $status,
        transactionStatuses: [$line],
    ))->toXml());
}

it('moves an unanswered instant payment to unknown and asks for its status', function (): void {
    $payment = sepaDeadlineSend($this->user, $this->account);
    $this->travel(16)->seconds();

    $this->artisan('sepa:instant-deadlines')->assertSuccessful();

    expect(sepaInquiries())->toBe(1)
        ->and($payment->fresh()?->status)->toBe(SepaPaymentStatus::Settled)
        ->and(sepaDeadlineStates($payment))->toBe(['pending', 'submitted', 'unknown', 'settled'])
        ->and(sepaDeadlineBalance($this->account))->toBe(7500);
});

it('leaves an instant payment alone inside its time limit', function (): void {
    $payment = sepaDeadlineSend($this->user, $this->account);
    $this->travel(9)->seconds();

    $this->artisan('sepa:instant-deadlines')->assertSuccessful();

    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Submitted)
        ->and(sepaInquiries())->toBe(0);
});

it('never moves an ordinary transfer to unknown', function (): void {
    $payment = sepaDeadlineSend($this->user, $this->account, 'Hans Muster', SepaScheme::Sct);
    $this->travel(2)->hours();

    $this->artisan('sepa:instant-deadlines')->assertSuccessful();

    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Submitted)
        ->and(sepaInquiries())->toBe(0);
});

it('settles an unknown payment when a late acceptance arrives', function (): void {
    $payment = sepaDeadlineSend($this->user, $this->account);
    $payment->moveTo(SepaPaymentStatus::Unknown);

    sepaStatusAnswer($payment, 'ACSC');

    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Settled)
        ->and(sepaDeadlineBalance($this->account))->toBe(7500);
});

it('refunds an unknown payment once when a late rejection arrives twice', function (): void {
    $payment = sepaDeadlineSend($this->user, $this->account);
    $payment->moveTo(SepaPaymentStatus::Unknown);

    sepaStatusAnswer($payment, 'RJCT', 'AB05');
    sepaStatusAnswer($payment, 'RJCT', 'AB05');

    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($payment->fresh()?->reason_code)->toBe('AB05')
        ->and(sepaDeadlineBalance($this->account))->toBe(10000)
        ->and(LedgerPosting::query()->where('reference', "sepa:out:{$payment->uuid}:refund")->count())->toBe(1);
});

it('asks again for an unknown payment only after a minute', function (): void {
    $payment = sepaDeadlineSend($this->user, $this->account);
    $payment->moveTo(SepaPaymentStatus::Unknown);
    $payment->mergeMetadata(['last_inquiry_at' => now()->subSeconds(30)->toIso8601String()]);

    $this->artisan('sepa:instant-deadlines')->assertSuccessful();
    expect(sepaInquiries())->toBe(0)
        ->and($payment->fresh()?->status)->toBe(SepaPaymentStatus::Unknown);

    $this->travel(31)->seconds();
    $this->artisan('sepa:instant-deadlines')->assertSuccessful();
    expect(sepaInquiries())->toBe(1)
        ->and($payment->fresh()?->status)->toBe(SepaPaymentStatus::Settled);
});

it('does nothing while SEPA is off', function (): void {
    $payment = sepaDeadlineSend($this->user, $this->account);
    config(['sepa.enabled' => false]);
    $this->travel(16)->seconds();

    $this->artisan('sepa:instant-deadlines')->assertSuccessful();

    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Submitted);
});

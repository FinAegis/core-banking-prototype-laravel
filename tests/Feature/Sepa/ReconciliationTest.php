<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Models\Account;
use App\Domain\ISO20022\ValueObjects\Camt053;
use App\Domain\ISO20022\ValueObjects\Pacs002;
use App\Domain\Sepa\Contracts\InboundMessageSink;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SepaReconciliation;
use App\Domain\Sepa\Models\SepaStatementEntry;
use App\Domain\Sepa\Models\SimulatorMessage;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Domain\Sepa\Services\SepaReconciliationService;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
});

function sepaReconSend(User $user, Account $account, string $name, string $key, SepaScheme $scheme = SepaScheme::Sct, string $amount = '25.00'): SepaPayment
{
    return app(SepaPaymentService::class)->send($user, new OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: $name,
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: $amount,
        remittanceInfo: null,
        idempotencyKey: $key,
        scheme: $scheme,
    ));
}

function sepaReconIncoming(Account $account, string $amount = '40.00'): SepaPayment
{
    $endToEndId = app(SimulatorTransport::class)->deliverIncoming(
        'Petras Petraitis',
        Iban::fromString('DE89370400440532013000'),
        app(IbanAllocator::class)->forAccount($account),
        $amount,
        'Rent',
    );
    app(SimulatorTransport::class)->runCycle();

    return SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('end_to_end_id', $endToEndId)->firstOrFail();
}

function sepaReconBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

function sepaReconRefunds(SepaPayment $payment): int
{
    return LedgerPosting::query()->where('reference', "sepa:out:{$payment->uuid}:refund")->count();
}

/**
 * @param array<int, array<string, string>> $entries
 */
function sepaReconStatement(string $id, array $entries, string $opening = '0.00', string $closing = '0.00', string $day = 'today'): Camt053
{
    /** @var array<int, array{amount: string, credit_debit: string, booking_date: string, reference: string, description: string}> $entries */
    return new Camt053(
        messageId: $id,
        creationDateTime: new DateTimeImmutable(),
        accountIban: Iban::lithuanian('12345', '00000000000')->value(),
        fromDate: new DateTimeImmutable($day),
        toDate: new DateTimeImmutable($day),
        openingBalance: $opening,
        closingBalance: $closing,
        currency: 'EUR',
        entries: $entries,
    );
}

/** @return array<int, string> */
function sepaReconCaseTypes(): array
{
    return SepaException::query()->orderBy('id')->pluck('type')->all();
}

it('matches a normal day', function (): void {
    $out = sepaReconSend($this->user, $this->account, 'Hans Muster', 'r-1');
    $returned = sepaReconSend($this->user, $this->account, 'RETURN AC04', 'r-2');
    $in = sepaReconIncoming($this->account);
    app(SimulatorTransport::class)->runCycle();

    expect($out->fresh()?->status)->toBe(SepaPaymentStatus::Settled)
        ->and($returned->fresh()?->status)->toBe(SepaPaymentStatus::Returned)
        ->and($in->fresh()?->status)->toBe(SepaPaymentStatus::Credited);

    app(SimulatorTransport::class)->produceStatement(new DateTimeImmutable('today'));

    $recon = SepaReconciliation::query()->sole();
    expect($recon->status)->toBe('matched')
        ->and($recon->entry_count)->toBe(4)
        ->and($recon->matched_count)->toBe(4)
        ->and($recon->booked_net_cents)->toBe($recon->entries_net_cents)
        ->and($recon->entries_net_cents)->toBe(-2500 + 4000)
        ->and(SepaStatementEntry::query()->where('outcome', '!=', 'matched')->count())->toBe(0)
        ->and(SepaStatementEntry::query()->pluck('kind')->sort()->values()->all())->toBe(['payment_in', 'payment_out', 'payment_out', 'return_in'])
        ->and(SepaException::query()->count())->toBe(0);
});

it('settles an unknown instant payment that the statement shows, and a late rejection changes nothing', function (): void {
    $payment = sepaReconSend($this->user, $this->account, 'TIMEOUT', 'r-3', SepaScheme::SctInst);
    // As after the instant deadline, without the inquiry the simulator would answer at once.
    expect($payment->refresh()->moveTo(SepaPaymentStatus::Unknown))->toBeTrue();
    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Unknown);

    app(SimulatorTransport::class)->produceStatement(new DateTimeImmutable('today'));

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Settled)
        ->and(sepaReconRefunds($payment))->toBe(0)
        ->and(sepaReconBalance($this->account))->toBe(7500);

    app(InboundMessageSink::class)->handle((new Pacs002(
        messageId: 'LATE1',
        creationDateTime: new DateTimeImmutable(),
        originalMessageId: $payment->message_id,
        originalMessageType: 'pacs.008.001.08',
        groupStatus: 'RJCT',
        transactionStatuses: [['original_end_to_end_id' => $payment->end_to_end_id, 'status' => 'RJCT', 'reason_code' => 'AB05']],
    ))->toXml());

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Settled)
        ->and(sepaReconRefunds($payment))->toBe(0)
        ->and(sepaReconBalance($this->account))->toBe(7500);
});

it('opens one case for an entry with no payment', function (): void {
    app(SepaReconciliationService::class)->reconcile(sepaReconStatement('ST-UNM', [[
        'amount'                => '12.00',
        'credit_debit'          => 'CRDT',
        'booking_date'          => now()->format('Y-m-d'),
        'reference'             => 'X1',
        'description'           => 'Unknown',
        'end_to_end_id'         => 'NO-SUCH-E2E',
        'bank_transaction_code' => 'ESCT',
    ]], '0.00', '12.00'));

    $cases = SepaException::query()->where('type', 'statement_unmatched')->get();
    expect($cases)->toHaveCount(1)
        ->and($cases[0]->sepa_payment_id)->toBeNull()
        ->and($cases[0]->details['entry']['end_to_end_id'] ?? null)->toBe('NO-SUCH-E2E')
        ->and(SepaStatementEntry::query()->sole()->outcome)->toBe('unmatched');
});

it('opens a conflict when the statement shows money for a payment we rejected', function (): void {
    $payment = sepaReconSend($this->user, $this->account, 'REJECT AC04', 'r-4');
    app(SimulatorTransport::class)->runCycle();
    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Rejected);

    app(SepaReconciliationService::class)->reconcile(sepaReconStatement('ST-CONF', [[
        'amount'                => '25.00',
        'credit_debit'          => 'DBIT',
        'booking_date'          => now()->format('Y-m-d'),
        'reference'             => 'X2',
        'description'           => 'Payment',
        'end_to_end_id'         => $payment->end_to_end_id,
        'bank_transaction_code' => 'ESCT',
    ]], '0.00', '-25.00'));

    expect(SepaException::query()->where('type', 'statement_conflict')->where('sepa_payment_id', $payment->id)->count())->toBe(1)
        ->and($payment->refresh()->status)->toBe(SepaPaymentStatus::Rejected)
        ->and(sepaReconRefunds($payment))->toBe(1)
        ->and(sepaReconBalance($this->account))->toBe(10000);
});

it('opens a conflict when the operator rejected a payment that the system settled', function (): void {
    $payment = sepaReconSend($this->user, $this->account, 'Hans Muster', 'r-5');
    expect($payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => 'OPER', 'rejected_at' => now()]))->toBeTrue();
    app(SepaPaymentService::class)->ensureRefund($payment->refresh());

    app(SimulatorTransport::class)->runCycle();
    app(SimulatorTransport::class)->produceStatement(new DateTimeImmutable('today'));

    expect(SepaException::query()->where('type', 'statement_conflict')->where('sepa_payment_id', $payment->id)->count())->toBe(1)
        ->and($payment->refresh()->status)->toBe(SepaPaymentStatus::Rejected)
        ->and(sepaReconRefunds($payment))->toBe(1)
        ->and(sepaReconBalance($this->account))->toBe(10000);
});

it('opens a missing case for a booked payment the statement does not show', function (): void {
    $payment = sepaReconSend($this->user, $this->account, 'Hans Muster', 'r-6');
    app(SimulatorTransport::class)->runCycle();
    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Settled);

    SimulatorMessage::query()->where('direction', SimulatorMessage::TO_SYSTEM)->where('message_type', 'pacs.008')->delete();
    app(SimulatorTransport::class)->produceStatement(new DateTimeImmutable('today'));

    expect(SepaException::query()->where('type', 'statement_missing')->where('sepa_payment_id', $payment->id)->count())->toBe(1)
        ->and(SepaReconciliation::query()->sole()->status)->toBe('differences')
        ->and($payment->refresh()->status)->toBe(SepaPaymentStatus::Settled);
});

it('opens a balance case when the opening differs from the previous closing', function (): void {
    $service = app(SepaReconciliationService::class);
    $service->reconcile(sepaReconStatement('ST-D1', [], '0.00', '0.00', 'yesterday'));
    $service->reconcile(sepaReconStatement('ST-D2', [], '500.00', '500.00', 'today'));

    $cases = SepaException::query()->where('type', 'statement_balance_mismatch')->get();
    expect($cases)->toHaveCount(1)
        ->and($cases[0]->details['opening_cents'] ?? null)->toBe(50000)
        ->and($cases[0]->details['previous_closing_cents'] ?? null)->toBe(0)
        ->and(SepaReconciliation::query()->where('statement_message_id', 'ST-D1')->value('status'))->toBe('matched')
        ->and(SepaReconciliation::query()->where('statement_message_id', 'ST-D2')->value('status'))->toBe('differences');
});

it('ignores the same statement delivered twice', function (): void {
    $payment = sepaReconSend($this->user, $this->account, 'REJECT AC04', 'r-7');
    app(SimulatorTransport::class)->runCycle();
    $statement = sepaReconStatement('ST-TWICE', [[
        'amount'                => '25.00',
        'credit_debit'          => 'DBIT',
        'booking_date'          => now()->format('Y-m-d'),
        'reference'             => 'X3',
        'description'           => 'Payment',
        'end_to_end_id'         => $payment->end_to_end_id,
        'bank_transaction_code' => 'ESCT',
    ]], '0.00', '-25.00');

    app(InboundMessageSink::class)->handle($statement->toXml());
    $cases = sepaReconCaseTypes();
    $status = $payment->refresh()->status;
    expect($cases)->not->toBeEmpty();

    app(InboundMessageSink::class)->handle($statement->toXml());

    expect(sepaReconCaseTypes())->toBe($cases)
        ->and($payment->refresh()->status)->toBe($status)
        ->and(SepaReconciliation::query()->count())->toBe(1)
        ->and(app(SepaReconciliationService::class)->reconcile($statement))->toBeNull();
});

it('produces the statement for a given day from the schedule command', function (): void {
    $this->artisan('sepa:simulator-statement', ['--date' => '2026-12-09'])->assertExitCode(0);

    expect(SepaReconciliation::query()->sole()->business_date->format('Y-m-d'))->toBe('2026-12-09');
});

it('counts a payment that a statement settled on that statement day only', function (): void {
    $payment = sepaReconSend($this->user, $this->account, 'TIMEOUT', 'r-8', SepaScheme::SctInst);
    expect($payment->refresh()->moveTo(SepaPaymentStatus::Unknown))->toBeTrue();
    $service = app(SepaReconciliationService::class);

    $yesterday = $service->reconcile(sepaReconStatement('ST-Y', [[
        'amount'                => '25.00',
        'credit_debit'          => 'DBIT',
        'booking_date'          => now()->subDay()->format('Y-m-d'),
        'reference'             => 'Y1',
        'description'           => 'Payment',
        'end_to_end_id'         => $payment->end_to_end_id,
        'bank_transaction_code' => 'ESCT',
    ]], '0.00', '-25.00', 'yesterday'));
    $today = $service->reconcile(sepaReconStatement('ST-T', [], '-25.00', '-25.00', 'today'));

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Settled)
        ->and($yesterday?->status)->toBe('matched')
        ->and($yesterday?->booked_net_cents)->toBe(-2500)
        ->and($today?->status)->toBe('matched')
        ->and($today?->booked_net_cents)->toBe(0)
        ->and(SepaException::query()->count())->toBe(0);
});

it('opens a case for a statement whose check stopped halfway', function (): void {
    $statement = sepaReconStatement('STMT-HALF', [
        ['amount' => '9.99', 'credit_debit' => 'CRDT', 'booking_date' => now()->format('Y-m-d'), 'reference' => 'NOBODY', 'description' => 'x'],
    ], '0.00', '9.99');

    // The first run dies after it wrote its row.
    SepaStatementEntry::creating(fn (): never => throw new RuntimeException('database went away'));
    expect(fn () => app(SepaReconciliationService::class)->reconcile($statement))->toThrow(RuntimeException::class, 'database went away');
    SepaStatementEntry::flushEventListeners();
    expect(SepaReconciliation::query()->sole()->status)->toBe('processing');

    // A redelivery soon after is still left alone: the first run may be busy.
    expect(app(SepaReconciliationService::class)->reconcile($statement))->toBeNull()
        ->and(SepaException::query()->count())->toBe(0);

    $this->travel(11)->minutes();
    $this->artisan('sepa:scan-exceptions')->assertSuccessful();
    $this->artisan('sepa:scan-exceptions')->assertSuccessful();

    $case = SepaException::query()->sole();
    expect($case->type)->toBe('statement_incomplete')
        ->and($case->details['statement'] ?? null)->toBe('STMT-HALF')
        ->and(SepaReconciliation::query()->sole()->status)->toBe('incomplete');
});

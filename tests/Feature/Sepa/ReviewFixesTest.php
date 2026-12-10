<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Account\Models\Account;
use App\Domain\ISO20022\Services\MessageParser;
use App\Domain\ISO20022\ValueObjects\Camt029;
use App\Domain\ISO20022\ValueObjects\Camt056;
use App\Domain\Sepa\Contracts\InboundMessageSink;
use App\Domain\Sepa\Contracts\SepaTransport;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaRecallRefused;
use App\Domain\Sepa\Exceptions\TransportException;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SimulatorMessage;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Domain\Sepa\Services\SepaRecallService;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');
});

/**
 * The simulator, except that messages of the named type are not sent.
 */
function sepaFailingTransport(string $messageType): void
{
    $simulator = app(SimulatorTransport::class);
    app()->instance(SepaTransport::class, new class ($simulator, $messageType) implements SepaTransport {
        public function __construct(private SimulatorTransport $simulator, private string $type)
        {
        }

        public function submit(string $xml, SepaScheme $scheme): void
        {
            if (str_contains($xml, 'xsd:' . $this->type . '.')) {
                throw TransportException::notSentBecause('line down');
            }
            $this->simulator->submit($xml, $scheme);
        }
    });
    app()->forgetInstance(SepaRecallService::class);
    app()->forgetInstance(SepaPaymentService::class);
}

function sepaFixBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

function sepaFixIncoming(Account $account, SepaScheme $scheme = SepaScheme::Sct): ?SepaPayment
{
    $endToEndId = app(SimulatorTransport::class)->deliverIncoming(
        'Petras Petraitis',
        Iban::fromString('DE89370400440532013000'),
        app(IbanAllocator::class)->forAccount($account),
        '40.00',
        'Rent',
        $scheme,
    );
    if ($scheme === SepaScheme::Sct) {
        app(SimulatorTransport::class)->runCycle();
    }

    return SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('end_to_end_id', $endToEndId)->first();
}

function sepaFixRecallCase(Account $account): SepaException
{
    $incoming = sepaFixIncoming($account);
    assert($incoming instanceof SepaPayment);
    app(SimulatorTransport::class)->recallIncoming($incoming);
    app(SimulatorTransport::class)->runCycle();

    return SepaException::query()->where('type', 'recall_received')->firstOrFail();
}

it('will not refuse a recall whose money was already taken for the return', function (): void {
    $case = sepaFixRecallCase($this->account);
    sepaFailingTransport('pacs.004');

    expect(fn () => app(SepaRecallService::class)->answerIncoming($case, true, null, $this->admin))->toThrow(TransportException::class);
    expect(sepaFixBalance($this->account))->toBe(10000);

    expect(fn () => app(SepaRecallService::class)->answerIncoming($case->refresh(), false, null, $this->admin))->toThrow(SepaRecallRefused::class);
    expect(fn () => app(SepaExceptionQueue::class)->resolve($case->refresh(), $this->admin, 'closing'))->toThrow(SepaRecallRefused::class);
    expect($case->refresh()->status)->toBe('open');

    app()->forgetInstance(SepaTransport::class);
    app()->forgetInstance(SepaRecallService::class);
    expect(app(SepaRecallService::class)->answerIncoming($case->refresh(), true, null, $this->admin))->toBeTrue()
        ->and(sepaFixBalance($this->account))->toBe(10000);
});

it('closes a received recall only with an answer', function (): void {
    $case = sepaFixRecallCase($this->account);

    expect(fn () => app(SepaExceptionQueue::class)->resolve($case, $this->admin, 'done'))->toThrow(SepaRecallRefused::class);
    $this->artisan('sepa:resolve-exception', ['exception' => $case->uuid, '--note' => 'done', '--operator-email' => $this->admin->email])->assertFailed();
    expect($case->refresh()->status)->toBe('open');
});

it('records no recall when the request could not be sent, so it can be sent again', function (): void {
    $payment = app(SepaPaymentService::class)->send($this->user, new OutgoingPayment(
        accountUuid: $this->account->uuid,
        creditorName: 'Hans Muster',
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '25.00',
        remittanceInfo: null,
        idempotencyKey: 'fix-rcl-1',
    ));
    app(SimulatorTransport::class)->runCycle();
    sepaFailingTransport('camt.056');

    expect(fn () => app(SepaRecallService::class)->recallOutgoing($payment->refresh(), 'DUPL', $this->admin))->toThrow(SepaRecallRefused::class);
    expect($payment->refresh()->metadata['recall'] ?? null)->toBeNull();
    $this->artisan('sepa:recall', ['payment' => $payment->uuid, '--reason' => 'DUPL', '--operator-email' => $this->admin->email])->assertFailed();

    app()->forgetInstance(SepaTransport::class);
    app()->forgetInstance(SepaRecallService::class);
    app(SepaRecallService::class)->recallOutgoing($payment->refresh(), 'DUPL', $this->admin);
    expect($payment->refresh()->metadata['recall']['case_id'] ?? null)->toBe('FAE-RCL-' . $payment->uuid);
});

it('refuses a recall of a payment that was never credited instead of queueing it', function (): void {
    $iban = app(IbanAllocator::class)->forAccount($this->account);
    $received = SepaPayment::open([
        'uuid'          => (string) Str::uuid(),
        'direction'     => SepaDirection::Incoming,
        'scheme'        => SepaScheme::Sct,
        'status'        => SepaPaymentStatus::Received,
        'account_uuid'  => $this->account->uuid,
        'amount_cents'  => 4000,
        'currency'      => 'EUR',
        'debtor_name'   => 'Petras Petraitis',
        'debtor_iban'   => 'DE89370400440532013000',
        'creditor_name' => '',
        'creditor_iban' => $iban->value(),
        'end_to_end_id' => 'E2E-RCV-1',
        'message_id'    => 'MSG-RCV-1',
        'uetr'          => (string) Str::uuid(),
    ]);

    app(InboundMessageSink::class)->handle((new Camt056(
        messageId: 'RCL-RCV-1',
        creationDateTime: new DateTimeImmutable(),
        caseId: 'CASE-RCV-1',
        originalMessageId: 'MSG-RCV-1',
        originalMessageType: 'pacs.008.001.08',
        originalEndToEndId: 'E2E-RCV-1',
        originalUetr: '',
        amount: '40.00',
        currency: 'EUR',
        reasonCode: 'DUPL',
        reasonInfo: null,
    ))->toXml());

    expect(SepaException::query()->where('type', 'recall_received')->count())->toBe(0);
    $answers = SimulatorMessage::query()->where('direction', 'to_system')->where('message_type', 'camt.029')->get()
        ->map(fn (SimulatorMessage $m): object => app(MessageParser::class)->parseXml($m->xml))->values();
    expect($answers)->toHaveCount(1);
    assert($answers[0] instanceof Camt029);
    expect($answers[0]->status)->toBe('RJCR');

    $case = app(SepaExceptionQueue::class)->open('recall_received', $received, ['case_id' => 'CASE-RCV-1']);
    expect(app(SepaRecallService::class)->answerIncoming($case, true, null, $this->admin))->toBeFalse()
        ->and(sepaFixBalance($this->account))->toBe(10000)
        ->and($case->refresh()->status)->toBe('open');
});

it('scans only recent rejected and returned payments for missing refunds', function (): void {
    $this->freezeTime();
    $old = SepaPayment::open([
        'uuid'          => (string) Str::uuid(),
        'direction'     => SepaDirection::Outgoing,
        'scheme'        => SepaScheme::Sct,
        'status'        => SepaPaymentStatus::Rejected,
        'account_uuid'  => $this->account->uuid,
        'amount_cents'  => 2500,
        'currency'      => 'EUR',
        'debtor_name'   => 'Ona Onaite',
        'debtor_iban'   => 'LT121000011101001000',
        'creditor_name' => 'Hans Muster',
        'creditor_iban' => 'DE89370400440532013000',
        'end_to_end_id' => 'E2E-OLD-1',
        'message_id'    => 'MSG-OLD-1',
        'uetr'          => (string) Str::uuid(),
    ]);
    app(LedgerPostingService::class)->post(new PostingRequest(
        reference: "sepa:out:{$old->uuid}",
        kind: 'withdrawal',
        legs: [new PostingLeg($this->account->uuid, 'EUR', -2500, 'withdrawal', 'SEPA transfer')],
    ));
    $this->travel(8)->days();

    $this->artisan('sepa:scan-exceptions')->assertSuccessful();

    expect(sepaFixBalance($this->account))->toBe(7500);
});

it('does not reopen a case the operator already closed for the same payment', function (): void {
    $this->freezeTime();
    $payment = SepaPayment::open([
        'uuid'          => (string) Str::uuid(),
        'direction'     => SepaDirection::Outgoing,
        'scheme'        => SepaScheme::Sct,
        'status'        => SepaPaymentStatus::Pending,
        'account_uuid'  => $this->account->uuid,
        'amount_cents'  => 2500,
        'currency'      => 'EUR',
        'debtor_name'   => 'Ona Onaite',
        'debtor_iban'   => 'LT121000011101001000',
        'creditor_name' => 'Hans Muster',
        'creditor_iban' => 'DE89370400440532013000',
        'end_to_end_id' => 'E2E-STK-1',
        'message_id'    => 'MSG-STK-1',
        'uetr'          => (string) Str::uuid(),
    ]);
    app(LedgerPostingService::class)->post(new PostingRequest(
        reference: "sepa:out:{$payment->uuid}",
        kind: 'withdrawal',
        legs: [new PostingLeg($this->account->uuid, 'EUR', -2500, 'withdrawal', 'SEPA transfer')],
    ));
    $this->travel(16)->minutes();

    $this->artisan('sepa:scan-exceptions')->assertSuccessful();
    $case = SepaException::query()->where('type', 'stuck_pending')->firstOrFail();
    app(SepaExceptionQueue::class)->resolve($case, $this->admin, 'Checked with the system; waiting for its answer.');

    $this->travel(10)->minutes();
    $this->artisan('sepa:scan-exceptions')->assertSuccessful();

    expect(SepaException::query()->where('type', 'stuck_pending')->count())->toBe(1);
});

it('credits an incoming instant payment only after its answer was sent', function (): void {
    sepaFailingTransport('pacs.002');

    $payment = sepaFixIncoming($this->account, SepaScheme::SctInst);

    expect($payment)->not->toBeNull();
    assert($payment instanceof SepaPayment);
    expect($payment->status)->not->toBe(SepaPaymentStatus::Credited)
        ->and(sepaFixBalance($this->account))->toBe(10000)
        ->and(SepaException::query()->where('type', 'answer_not_sent')->where('sepa_payment_id', $payment->id)->count())->toBe(1);
});

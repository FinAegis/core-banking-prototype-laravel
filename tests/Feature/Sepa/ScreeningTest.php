<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Models\Account;
use App\Domain\ISO20022\Services\MessageParser;
use App\Domain\ISO20022\ValueObjects\Pacs002;
use App\Domain\Sepa\Contracts\SepaScreening;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SimulatorMessage;
use App\Domain\Sepa\Screening\ScreeningGate;
use App\Domain\Sepa\Screening\ScreeningResult;
use App\Domain\Sepa\Screening\ScreeningSubject;
use App\Domain\Sepa\Screening\SimulatedSepaScreening;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
});

function sepaScreenBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

function sepaScreenBind(Closure $screen): void
{
    app()->instance(SepaScreening::class, new class ($screen) implements SepaScreening {
        public function __construct(private Closure $screen)
        {
        }

        public function screen(ScreeningSubject $subject): ScreeningResult
        {
            return ($this->screen)($subject);
        }
    });
}

function sepaScreenIncoming(Account $account, string $debtor, SepaScheme $scheme): SepaPayment
{
    $endToEndId = app(SimulatorTransport::class)->deliverIncoming(
        $debtor,
        Iban::fromString('DE89370400440532013000'),
        app(IbanAllocator::class)->forAccount($account),
        '40.00',
        'Rent',
        $scheme,
    );
    if ($scheme === SepaScheme::Sct) {
        app(SimulatorTransport::class)->runCycle();
    }

    return SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('end_to_end_id', $endToEndId)->firstOrFail();
}

/**
 * The status lines we sent to the system for this payment.
 *
 * @return list<array<string, mixed>>
 */
function sepaScreenAnswers(SepaPayment $payment): array
{
    $lines = [];
    foreach (SimulatorMessage::query()->where('direction', SimulatorMessage::TO_SYSTEM)->where('message_type', 'pacs.002')->get() as $row) {
        $report = app(MessageParser::class)->parseXml($row->xml);
        if ($report instanceof Pacs002 && $report->originalMessageId === $payment->message_id) {
            foreach ($report->transactionStatuses as $line) {
                $lines[] = $line;
            }
        }
    }

    return $lines;
}

it('holds an ordinary outgoing payment to a listed name: debited, not sent, with a case', function (): void {
    Sanctum::actingAs($this->user, ['read', 'write', 'delete']);

    $this->postJson('/api/v1/sepa/payments', [
        'account_uuid'  => $this->account->uuid,
        'creditor_name' => 'Sanctioned Person',
        'creditor_iban' => 'DE89370400440532013000',
        'amount'        => '12.50',
    ], ['Idempotency-Key' => 'sepa-screen-key-0001'])
        ->assertStatus(201)
        ->assertJsonPath('data.status', 'held');

    $payment = SepaPayment::query()->sole();
    $case = SepaException::query()->sole();
    expect($payment->status)->toBe(SepaPaymentStatus::Held)
        ->and(sepaScreenBalance($this->account))->toBe(8750)
        ->and(SimulatorMessage::query()->where('direction', SimulatorMessage::TO_SYSTEM)->where('message_type', 'pacs.008')->count())->toBe(0)
        ->and($case->type)->toBe('screening_hit')
        ->and($case->sepa_payment_id)->toBe($payment->id)
        ->and($case->details)->toMatchArray([
            'direction'    => 'outgoing',
            'user_id'      => $this->user->id,
            'account_uuid' => $this->account->uuid,
            'name'         => 'Sanctioned Person',
            'iban'         => 'DE89370400440532013000',
            'amount'       => '12.50',
            'list'         => 'simulated',
        ]);
});

it('sends an instant payment to a listed name without checking it (Article 5d(2))', function (): void {
    $payment = app(SepaPaymentService::class)->send($this->user, new OutgoingPayment(
        accountUuid: $this->account->uuid,
        creditorName: 'Sanctioned Person',
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '12.50',
        remittanceInfo: null,
        idempotencyKey: 'screen-inst-1',
        scheme: SepaScheme::SctInst,
        payeeCheckAccepted: true,
    ));

    expect($payment->status)->not->toBe(SepaPaymentStatus::Held)
        ->and($payment->status)->not->toBe(SepaPaymentStatus::Rejected)
        ->and(SepaException::query()->where('type', 'screening_hit')->count())->toBe(0);
});

it('refuses an outgoing instant payment when screening throws', function (): void {
    sepaScreenBind(fn (): ScreeningResult => throw new RuntimeException('screening down'));

    expect(fn () => app(SepaPaymentService::class)->send($this->user, new OutgoingPayment(
        accountUuid: $this->account->uuid,
        creditorName: 'Hans Muster',
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '25.00',
        remittanceInfo: null,
        idempotencyKey: 'screen-k-2',
        scheme: SepaScheme::SctInst,
    )))->toThrow(SepaPaymentRefused::class, 'Payments cannot be checked right now. Please try again in a few minutes.');

    expect(SepaPayment::query()->count())->toBe(0)
        ->and(sepaScreenBalance($this->account))->toBe(10000)
        ->and(SepaException::query()->count())->toBe(0);
});

it('counts a slow answer as unavailable', function (): void {
    config(['sepa.screening.budget_ms' => 10]);
    sepaScreenBind(function (): ScreeningResult {
        usleep(50_000);

        return ScreeningResult::clear();
    });

    $result = app(ScreeningGate::class)->check(new ScreeningSubject('outgoing', 'Hans Muster', 'DE89370400440532013000', 2500, null));

    expect($result->outcome)->toBe(ScreeningResult::UNAVAILABLE);
});

it('freezes incoming payments from a listed name: accepted, never credited, never sent back', function (SepaScheme $scheme): void {
    $payment = sepaScreenIncoming($this->account, 'Blocked Company Ltd.', $scheme);

    expect($payment->status)->toBe(SepaPaymentStatus::Frozen)
        ->and($payment->settled_at)->not->toBeNull()
        ->and(sepaScreenBalance($this->account))->toBe(10000)
        ->and(collect(sepaScreenAnswers($payment))->pluck('status')->all())->toBe(['ACSC'])
        ->and(LedgerPosting::query()->where('reference', 'like', "sepa:in:{$payment->message_id}%")->count())->toBe(0);

    $case = SepaException::query()->where('sepa_payment_id', $payment->id)->sole();
    expect($case->type)->toBe('screening_hit')
        ->and($case->details['direction'] ?? null)->toBe('incoming')
        ->and((string) $case->note)->toContain('The payment is frozen')
        ->and($case->details['name'] ?? null)->toBe('Blocked Company Ltd.');
})->with([
    'ordinary' => [SepaScheme::Sct],
]);

it('credits an incoming instant payment from a listed name without checking it (Article 5d(2))', function (): void {
    $payment = sepaScreenIncoming($this->account, 'Blocked Company Ltd.', SepaScheme::SctInst);

    expect($payment->status)->toBe(SepaPaymentStatus::Credited)
        ->and(sepaScreenBalance($this->account))->toBe(14000)
        ->and(SepaException::query()->count())->toBe(0);
});

it('rejects an incoming instant payment with MS03 when screening is unavailable', function (): void {
    sepaScreenBind(fn (): ScreeningResult => throw new RuntimeException('screening down'));

    $payment = sepaScreenIncoming($this->account, 'Petras Petraitis', SepaScheme::SctInst);

    expect($payment->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($payment->reason_code)->toBe('MS03')
        ->and(sepaScreenBalance($this->account))->toBe(10000)
        ->and(sepaScreenAnswers($payment)[0]['reason_code'] ?? null)->toBe('MS03')
        ->and(SepaException::query()->count())->toBe(0);
});

it('does not hit a name that only contains part of a listed name', function (): void {
    $screening = new SimulatedSepaScreening();

    expect($screening->screen(new ScreeningSubject('outgoing', 'Person Sanctionedson', 'DE89370400440532013000', 100, null))->outcome)->toBe(ScreeningResult::CLEAR)
        ->and($screening->screen(new ScreeningSubject('outgoing', 'Mr. Sanctioned  Person', 'DE89370400440532013000', 100, null))->outcome)->toBe(ScreeningResult::HIT)
        ->and($screening->screen(new ScreeningSubject('incoming', 'Blöcked Company, Ltd', 'DE89370400440532013000', 100, null))->outcome)->toBe(ScreeningResult::HIT);
});

it('finishes a repeat of a credited payment without screening it again', function (): void {
    $payment = sepaScreenIncoming($this->account, 'Petras Petraitis', SepaScheme::Sct);
    expect(sepaScreenBalance($this->account))->toBe(14000);

    // The first delivery credited the money and stopped before the state change.
    SepaPayment::query()->whereKey($payment->id)->update(['status' => SepaPaymentStatus::Received->value]);
    $xml = SimulatorMessage::query()->where('direction', SimulatorMessage::FROM_SYSTEM)->where('message_type', 'pacs.008')->latest('id')->firstOrFail()->xml;
    sepaScreenBind(fn (): ScreeningResult => throw new RuntimeException('screening down'));

    app(App\Domain\Sepa\Services\SepaInboundHandler::class)->handle($xml);

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Credited)
        ->and(sepaScreenBalance($this->account))->toBe(14000)
        ->and(collect(sepaScreenAnswers($payment))->pluck('status')->unique()->all())->toBe(['ACSC']);
});

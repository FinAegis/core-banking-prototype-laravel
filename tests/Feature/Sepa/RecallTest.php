<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Models\AuditLog;
use App\Domain\ISO20022\Services\MessageParser;
use App\Domain\ISO20022\ValueObjects\Camt029;
use App\Domain\ISO20022\ValueObjects\Pacs004;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Exceptions\SepaRecallRefused;
use App\Domain\Sepa\Models\SepaEvent;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SimulatorMessage;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Domain\Sepa\Services\SepaRecallService;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');
});

function sepaRecallSend(User $user, Account $account, string $name = 'Hans Muster', string $key = 'rcl-k-1'): SepaPayment
{
    $payment = app(SepaPaymentService::class)->send($user, new OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: $name,
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '25.00',
        remittanceInfo: null,
        idempotencyKey: $key,
    ));
    app(SimulatorTransport::class)->runCycle();

    return $payment->refresh();
}

function sepaRecallBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

function sepaRecallIncoming(Account $account, string $amount = '40.00'): SepaPayment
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

/** @return array<int, object> */
function sepaSentToSystem(string $type): array
{
    return SimulatorMessage::query()->where('direction', 'to_system')->where('message_type', $type)->orderBy('id')->get()
        ->map(fn (SimulatorMessage $m): object => app(MessageParser::class)->parseXml($m->xml))->values()->all();
}

it('recalls a settled payment and gets the money back', function (): void {
    $payment = sepaRecallSend($this->user, $this->account);
    expect($payment->status)->toBe(SepaPaymentStatus::Settled)->and(sepaRecallBalance($this->account))->toBe(7500);

    app(SepaRecallService::class)->recallOutgoing($payment, 'DUPL', $this->admin);
    expect(sepaSentToSystem('camt.056'))->toHaveCount(1)
        ->and($payment->fresh()?->metadata['recall']['reason'] ?? null)->toBe('DUPL');

    app(SimulatorTransport::class)->runCycle();

    $payment->refresh();
    expect($payment->status)->toBe(SepaPaymentStatus::Returned)
        ->and($payment->reason_code)->toBe('FOCR')
        ->and($payment->metadata['recall']['outcome'] ?? null)->toBe('accepted')
        ->and(sepaRecallBalance($this->account))->toBe(10000)
        ->and(AuditLog::query()->where('action', 'sepa.recall_requested')->count())->toBe(1)
        ->and(SepaEvent::query()->where('aggregate_uuid', $payment->uuid)->where('event_class', 'sepa_recall_requested')->count())->toBe(1);
});

it('records a refused recall and keeps the payment settled', function (): void {
    $payment = sepaRecallSend($this->user, $this->account, 'REFUSE RECALL Ltd');

    app(SepaRecallService::class)->recallOutgoing($payment, 'CUST', $this->admin);
    app(SimulatorTransport::class)->runCycle();

    $payment->refresh();
    expect($payment->status)->toBe(SepaPaymentStatus::Settled)
        ->and($payment->metadata['recall']['outcome'] ?? null)->toBe('refused')
        ->and($payment->metadata['recall']['answer_reason'] ?? null)->toBe('CUST')
        ->and(sepaRecallBalance($this->account))->toBe(7500)
        ->and(SepaEvent::query()->where('aggregate_uuid', $payment->uuid)->where('event_class', 'sepa_recall_answered')->count())->toBe(1);
});

it('recalls only settled payments, and only once', function (): void {
    $submitted = app(SepaPaymentService::class)->send($this->user, new OutgoingPayment(
        accountUuid: $this->account->uuid,
        creditorName: 'Hans Muster',
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '5.00',
        remittanceInfo: null,
        idempotencyKey: 'rcl-sub-1',
    ));
    expect(fn () => app(SepaRecallService::class)->recallOutgoing($submitted, 'DUPL', $this->admin))->toThrow(SepaRecallRefused::class);

    app(SimulatorTransport::class)->runCycle();
    $settled = $submitted->refresh();
    app(SepaRecallService::class)->recallOutgoing($settled, 'DUPL', $this->admin);

    expect(fn () => app(SepaRecallService::class)->recallOutgoing($settled->refresh(), 'DUPL', $this->admin))->toThrow(SepaRecallRefused::class);
    expect(sepaSentToSystem('camt.056'))->toHaveCount(1);
});

it('refuses a recall by someone who is not an admin', function (): void {
    $payment = sepaRecallSend($this->user, $this->account);

    expect(fn () => app(SepaRecallService::class)->recallOutgoing($payment, 'DUPL', $this->user))->toThrow(SepaOperatorRefused::class);
    expect(sepaSentToSystem('camt.056'))->toHaveCount(0);
});

it('puts a recall of a credited payment in the queue and returns it once when accepted', function (): void {
    $incoming = sepaRecallIncoming($this->account);
    expect(sepaRecallBalance($this->account))->toBe(14000);

    app(SimulatorTransport::class)->recallIncoming($incoming);
    app(SimulatorTransport::class)->runCycle();
    app(SimulatorTransport::class)->recallIncoming($incoming);
    app(SimulatorTransport::class)->runCycle();

    $cases = SepaException::query()->where('type', 'recall_received')->get();
    expect($cases)->toHaveCount(1)->and(sepaRecallBalance($this->account))->toBe(14000);

    expect(app(SepaRecallService::class)->answerIncoming($cases[0], true, null, $this->admin))->toBeTrue();
    expect(app(SepaRecallService::class)->answerIncoming($cases[0]->refresh(), true, null, $this->admin))->toBeFalse();

    $returns = sepaSentToSystem('pacs.004');
    expect($returns)->toHaveCount(1);
    assert($returns[0] instanceof Pacs004);
    expect($returns[0]->returnReasonCode)->toBe('FOCR')
        ->and($returns[0]->returnedAmount)->toBe('40.00')
        ->and($incoming->fresh()?->status)->toBe(SepaPaymentStatus::Returned)
        ->and(sepaRecallBalance($this->account))->toBe(10000)
        ->and(LedgerPosting::query()->where('reference', "sepa:in:{$incoming->message_id}:{$incoming->end_to_end_id}:return")->count())->toBe(1)
        ->and($cases[0]->refresh()->status)->toBe('resolved')
        ->and(AuditLog::query()->where('action', 'sepa.recall_answered')->count())->toBe(1);
});

it('keeps the case open when the customer has already spent the money', function (): void {
    $incoming = sepaRecallIncoming($this->account, '40.00');
    LedgerBalances::seed($this->account->uuid, 'EUR', 1000);

    app(SimulatorTransport::class)->recallIncoming($incoming);
    app(SimulatorTransport::class)->runCycle();
    $case = SepaException::query()->where('type', 'recall_received')->firstOrFail();

    expect(app(SepaRecallService::class)->answerIncoming($case, true, null, $this->admin))->toBeFalse();

    $case->refresh();
    expect($case->status)->toBe('open')
        ->and($case->note)->toBe('There is not enough money in the account to return this payment.')
        ->and(sepaSentToSystem('pacs.004'))->toHaveCount(0)
        ->and($incoming->fresh()?->status)->toBe(SepaPaymentStatus::Credited)
        ->and(sepaRecallBalance($this->account))->toBe(1000);
});

it('answers a refused recall with one camt.029', function (): void {
    $incoming = sepaRecallIncoming($this->account);
    app(SimulatorTransport::class)->recallIncoming($incoming);
    app(SimulatorTransport::class)->runCycle();
    $case = SepaException::query()->where('type', 'recall_received')->firstOrFail();

    expect(app(SepaRecallService::class)->answerIncoming($case, false, null, $this->admin))->toBeTrue();

    $answers = sepaSentToSystem('camt.029');
    expect($answers)->toHaveCount(1);
    assert($answers[0] instanceof Camt029);
    expect($answers[0]->status)->toBe('RJCR')
        ->and($answers[0]->reasonCode)->toBe('CUST')
        ->and($incoming->fresh()?->status)->toBe(SepaPaymentStatus::Credited)
        ->and(sepaRecallBalance($this->account))->toBe(14000)
        ->and($case->refresh()->status)->toBe('resolved');
});

it('refuses an answer by someone who is not an admin', function (): void {
    $incoming = sepaRecallIncoming($this->account);
    app(SimulatorTransport::class)->recallIncoming($incoming);
    app(SimulatorTransport::class)->runCycle();
    $case = SepaException::query()->where('type', 'recall_received')->firstOrFail();

    expect(fn () => app(SepaRecallService::class)->answerIncoming($case, true, null, $this->user))->toThrow(SepaOperatorRefused::class);
    expect($case->refresh()->status)->toBe('open')->and(sepaRecallBalance($this->account))->toBe(14000);
});

it('runs a recall and an answer from the command line', function (): void {
    $payment = sepaRecallSend($this->user, $this->account);

    $this->artisan('sepa:recall', ['payment' => $payment->uuid, '--reason' => 'DUPL', '--operator-email' => $this->admin->email])->assertSuccessful();
    $this->artisan('sepa:recall', ['payment' => $payment->uuid, '--reason' => 'DUPL', '--operator-email' => $this->user->email])->assertFailed();
    expect(sepaSentToSystem('camt.056'))->toHaveCount(1);

    $incoming = sepaRecallIncoming($this->account);
    app(SimulatorTransport::class)->recallIncoming($incoming);
    app(SimulatorTransport::class)->runCycle();
    $case = SepaException::query()->where('type', 'recall_received')->firstOrFail();

    $this->artisan('sepa:answer-recall', ['exception' => $case->uuid, 'decision' => 'refuse', '--reason' => 'LEGL', '--operator-email' => $this->admin->email])->assertSuccessful();
    expect($case->refresh()->status)->toBe('resolved');
});

it('lists the allowed refusal reasons in the help and refuses any other reason', function (): void {
    expect(SepaRecallService::refusalReasonList())->toBe('CUST, NOAS, NOOR, AC04, ARDT or LEGL');
    $this->artisan('help', ['command_name' => 'sepa:answer-recall'])
        ->expectsOutputToContain('CUST, NOAS, NOOR, AC04, ARDT or LEGL')
        ->assertSuccessful();

    $incoming = sepaRecallIncoming($this->account);
    app(SimulatorTransport::class)->recallIncoming($incoming);
    app(SimulatorTransport::class)->runCycle();
    $case = SepaException::query()->where('type', 'recall_received')->firstOrFail();

    $this->artisan('sepa:answer-recall', ['exception' => $case->uuid, 'decision' => 'refuse', '--reason' => 'XYZ1', '--operator-email' => $this->admin->email])
        ->expectsOutputToContain('A refusal reason must be one of CUST, NOAS, NOOR, AC04, ARDT or LEGL.')
        ->assertFailed();
    expect(sepaSentToSystem('camt.029'))->toHaveCount(0)
        ->and($case->refresh()->status)->toBe('open');
});

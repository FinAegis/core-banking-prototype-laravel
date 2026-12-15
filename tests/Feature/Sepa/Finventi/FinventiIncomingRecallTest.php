<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Exceptions\SepaRecallRefused;
use App\Domain\Sepa\Finventi\FinventiCancellationSync;
use App\Domain\Sepa\Finventi\FinventiIds;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaFinventiCancellation;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaRecallService;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\TestCase;
use Tests\Support\FinventiTestKit;
use Tests\Support\LedgerBalances;

/*
 * Recalls another bank sends us through Finventi for a payment we received.
 * The recall arrives through the cancellation webhook and goes to the
 * operator's queue; the operator's answer goes back to Finventi. Accepting
 * debits the customer once, through the ledger, and Finventi sends the
 * money back.
 */

beforeEach(function (): void {
    FinventiTestKit::enable();
    Http::preventStrayRequests();
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
    $this->iban = app(IbanAllocator::class)->forAccount($this->account)->value();
    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');
    // A Monday, so that the fifteen business days to answer are easy to count.
    $this->travelTo(now()->setDate(2026, 12, 14)->setTime(10, 0));
    $this->freezeTime();
    Http::fake([
        FinventiTestKit::API . '/v3/payments?*direction=INBOUND*' => Http::response(['data' => [], 'meta' => ['nextPageToken' => null]]),
    ]);
});

/**
 * A received payment of 40.00, Finventi payment 901, credited to the account.
 */
function incomingRecallCredited(TestCase $test, string $iban): SepaPayment
{
    Http::fake([
        FinventiTestKit::TOKEN_URL                => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/901' => Http::response(FinventiTestKit::payment([
            'id'               => 901,
            'direction'        => 'INBOUND',
            'status'           => 'COMPLETED',
            'instructedAmount' => 4000,
            'endToEndId'       => 'THEIR-E2E-901',
            'debtor'           => ['name' => 'Jonas Jonaitis', 'account' => ['iban' => 'DE89370400440532013000'], 'agent' => ['bic' => 'COBADEFFXXX']],
            'creditor'         => ['name' => 'Ona Onaite', 'account' => ['iban' => $iban], 'agent' => ['bic' => 'FINALT21XXX']],
        ])),
    ]);
    FinventiTestKit::webhook($test, FinventiTestKit::notification(['trx_id' => 901, 'direction' => 'INBOUND', 'status' => 'Completed', 'amount' => 4000, 'end_to_end_id' => 'THEIR-E2E-901']))->assertOk();

    $payment = SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('message_id', FinventiIds::incomingMessageId(901))->firstOrFail();
    expect($payment->status)->toBe(SepaPaymentStatus::Credited);

    return $payment;
}

/**
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function incomingRecallWebhook(array $overrides = []): array
{
    return array_replace(['cancellationId' => 88, 'trxId' => 901, 'direction' => 'INBOUND', 'schema' => 'SEPA', 'reason' => 'FRAD', 'status' => 'CANCELLATION_IN_PROGRESS'], $overrides);
}

/**
 * Finventi's own record of cancellation request 88, as GET returns it.
 *
 * @return array<string, mixed>
 */
function incomingRecallRequest(string $status, int $id = 88, int $paymentId = 901): array
{
    return ['id' => $id, 'transactionId' => $paymentId, 'direction' => 'INBOUND', 'reason' => 'FRAD', 'status' => $status, 'sepaMessageId' => 'X'];
}

function incomingRecallBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

function incomingRecallCase(): SepaException
{
    return SepaException::query()->where('type', 'recall_received')->firstOrFail();
}

/** @return list<array<mixed>> */
function incomingRecallResponses(int $id = 88): array
{
    return array_values(Http::recorded(fn (Request $request): bool => $request->url() === FinventiTestKit::API . "/v3/cancellation-requests/{$id}:respond")
        ->map(fn (array $pair): array => $pair[0]->data())
        ->all());
}

it('puts a recall of a credited payment in the operator queue once, with the day it must be answered by', function (): void {
    $payment = incomingRecallCredited($this, $this->iban);

    FinventiTestKit::webhook($this, incomingRecallWebhook())->assertOk();
    FinventiTestKit::webhook($this, incomingRecallWebhook())->assertOk();

    $cases = SepaException::query()->where('type', 'recall_received')->get();
    expect($cases)->toHaveCount(1)
        ->and($cases->first()?->sepa_payment_id)->toBe($payment->id)
        ->and($cases->first()?->details['case_id'] ?? null)->toBe('FNVC88')
        ->and($cases->first()?->details['reason_code'] ?? null)->toBe('FRAD')
        ->and(SepaFinventiCancellation::query()->where('cancellation_id', 88)->first()?->answer_by?->toDateString())->toBe('2027-01-06')
        ->and(incomingRecallResponses())->toBe([]);
});

it('sends the money back once when the operator accepts the recall', function (): void {
    $payment = incomingRecallCredited($this, $this->iban);
    Http::fake([
        FinventiTestKit::API . '/v3/cancellation-requests/88:respond' => Http::response(null, 200),
        FinventiTestKit::API . '/v1/cancellation-requests/88'         => Http::response(incomingRecallRequest('CANCELLATION_IN_PROGRESS')),
    ]);
    FinventiTestKit::webhook($this, incomingRecallWebhook())->assertOk();

    expect(app(SepaRecallService::class)->answerIncoming(incomingRecallCase(), true, null, $this->admin))->toBeTrue()
        ->and(app(SepaRecallService::class)->answerIncoming(incomingRecallCase(), true, null, $this->admin))->toBeFalse();

    FinventiTestKit::webhook($this, incomingRecallWebhook(['status' => 'RETURNING']))->assertOk();
    FinventiTestKit::webhook($this, incomingRecallWebhook(['status' => 'PAYMENT_RETURNED']))->assertOk();

    expect(incomingRecallResponses())->toBe([['responseCode' => 'ACCEPTED', 'responseDetails' => ['feeAmount' => 0]]])
        ->and(incomingRecallBalance($this->account))->toBe(10000)
        ->and($payment->refresh()->status)->toBe(SepaPaymentStatus::Returned)
        ->and(SepaException::query()->where('type', 'finventi_recall_answered_elsewhere')->count())->toBe(0);
});

it('refuses the recall with the operator\'s reason and the text Finventi requires', function (): void {
    $payment = incomingRecallCredited($this, $this->iban);
    Http::fake([FinventiTestKit::API . '/v3/cancellation-requests/88:respond' => Http::response(null, 200)]);
    FinventiTestKit::webhook($this, incomingRecallWebhook())->assertOk();

    expect(app(SepaRecallService::class)->answerIncoming(incomingRecallCase(), false, 'CUST', $this->admin))->toBeTrue();

    $responses = incomingRecallResponses();
    expect($responses)->toHaveCount(1)
        ->and($responses[0]['responseCode'] ?? null)->toBe('REJECTED')
        ->and($responses[0]['responseDetails']['rejectionReasonCode'] ?? null)->toBe('CUST')
        ->and(mb_strlen((string) ($responses[0]['responseDetails']['additionalInformation'] ?? '')))->toBeGreaterThan(0)
        ->and(incomingRecallBalance($this->account))->toBe(14000)
        ->and($payment->refresh()->status)->toBe(SepaPaymentStatus::Credited)
        ->and(SepaFinventiCancellation::query()->where('cancellation_id', 88)->value('status'))->toBe('REFUSING');
});

it('refuses at once a recall of a payment we do not have', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                                    => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/cancellation-requests/89:respond' => Http::response(null, 200),
    ]);

    FinventiTestKit::webhook($this, incomingRecallWebhook(['cancellationId' => 89, 'trxId' => 999]))->assertOk();
    FinventiTestKit::webhook($this, incomingRecallWebhook(['cancellationId' => 89, 'trxId' => 999]))->assertOk();

    $responses = incomingRecallResponses(89);
    expect($responses)->toHaveCount(1)
        ->and($responses[0]['responseDetails']['rejectionReasonCode'] ?? null)->toBe('NOOR')
        ->and(SepaException::query()->where('type', 'recall_received')->count())->toBe(0);
});

it('takes a "not respondable" answer as done when Finventi already shows our refusal', function (): void {
    incomingRecallCredited($this, $this->iban);
    Http::fake([
        FinventiTestKit::API . '/v3/cancellation-requests/88:respond' => Http::response(['code' => 'INVALID_STATE', 'message' => 'not in a respondable state'], 400),
        FinventiTestKit::API . '/v1/cancellation-requests/88'         => Http::response(incomingRecallRequest('REFUSING')),
    ]);
    FinventiTestKit::webhook($this, incomingRecallWebhook())->assertOk();

    expect(app(SepaRecallService::class)->answerIncoming(incomingRecallCase(), false, 'CUST', $this->admin))->toBeTrue()
        ->and(incomingRecallCase()->status)->not->toBe(SepaException::OPEN);
});

it('does not take a conflict answer as answered, because it means the scheme cannot be answered here', function (): void {
    incomingRecallCredited($this, $this->iban);
    Http::fake([
        FinventiTestKit::API . '/v3/cancellation-requests/88:respond' => Http::response(['code' => 'UNSUPPORTED_SCHEMA', 'message' => 'cannot respond'], 409),
        FinventiTestKit::API . '/v1/cancellation-requests/88'         => Http::response(incomingRecallRequest('REFUSING')),
    ]);
    FinventiTestKit::webhook($this, incomingRecallWebhook())->assertOk();

    expect(fn () => app(SepaRecallService::class)->answerIncoming(incomingRecallCase(), false, 'CUST', $this->admin))->toThrow(App\Domain\Sepa\Exceptions\TransportException::class)
        ->and(incomingRecallCase()->status)->toBe(SepaException::OPEN);
});

it('gives the money back and keeps the case open when Finventi refuses our acceptance because the recall was closed', function (): void {
    $payment = incomingRecallCredited($this, $this->iban);
    Http::fake([
        FinventiTestKit::API . '/v3/cancellation-requests/88:respond' => Http::response(['code' => 'INVALID_STATE', 'message' => 'not in a respondable state'], 400),
        // Open when we look before the debit, refused in the dashboard a moment later.
        FinventiTestKit::API . '/v1/cancellation-requests/88' => Http::sequence()
            ->push(incomingRecallRequest('CANCELLATION_IN_PROGRESS'))
            ->push(incomingRecallRequest('CANCELLATION_REFUSED'))
            ->whenEmpty(Http::response(incomingRecallRequest('CANCELLATION_REFUSED'))),
    ]);
    FinventiTestKit::webhook($this, incomingRecallWebhook())->assertOk();

    expect(app(SepaRecallService::class)->answerIncoming(incomingRecallCase(), true, null, $this->admin))->toBeFalse();

    $ledger = app(LedgerPostingService::class);
    $return = "sepa:in:{$payment->message_id}:{$payment->end_to_end_id}:return";
    expect($ledger->find($return))->not->toBeNull()
        ->and($ledger->find("{$return}:reversal"))->not->toBeNull()
        ->and(incomingRecallBalance($this->account))->toBe(14000)
        ->and(incomingRecallCase()->status)->toBe(SepaException::OPEN)
        ->and($payment->refresh()->status)->toBe(SepaPaymentStatus::Credited);

    // A second acceptance takes nothing and sends nothing.
    expect(app(SepaRecallService::class)->answerIncoming(incomingRecallCase(), true, null, $this->admin))->toBeFalse()
        ->and(incomingRecallResponses())->toHaveCount(1)
        ->and(incomingRecallBalance($this->account))->toBe(14000);
});

it('finishes the return when Finventi answers "not respondable" because our acceptance already went through', function (): void {
    $payment = incomingRecallCredited($this, $this->iban);
    Http::fake([
        FinventiTestKit::API . '/v3/cancellation-requests/88:respond' => Http::response(['code' => 'INVALID_STATE', 'message' => 'not in a respondable state'], 400),
        FinventiTestKit::API . '/v1/cancellation-requests/88'         => Http::sequence()
            ->push(incomingRecallRequest('CANCELLATION_IN_PROGRESS'))
            ->whenEmpty(Http::response(incomingRecallRequest('RETURNING'))),
    ]);
    FinventiTestKit::webhook($this, incomingRecallWebhook())->assertOk();

    expect(app(SepaRecallService::class)->answerIncoming(incomingRecallCase(), true, null, $this->admin))->toBeTrue()
        ->and(app(LedgerPostingService::class)->find("sepa:in:{$payment->message_id}:{$payment->end_to_end_id}:return:reversal"))->toBeNull()
        ->and(incomingRecallBalance($this->account))->toBe(10000)
        ->and($payment->refresh()->status)->toBe(SepaPaymentStatus::Returned);
});

it('takes no money when Finventi cannot tell whether the recall still waits', function (): void {
    incomingRecallCredited($this, $this->iban);
    Http::fake([FinventiTestKit::API . '/v1/cancellation-requests/88' => Http::response(null, 503)]);
    FinventiTestKit::webhook($this, incomingRecallWebhook())->assertOk();

    expect(app(SepaRecallService::class)->answerIncoming(incomingRecallCase(), true, null, $this->admin))->toBeFalse()
        ->and(incomingRecallBalance($this->account))->toBe(14000)
        ->and(incomingRecallResponses())->toBe([]);
});

it('lets only one operator answer a recall at a time', function (): void {
    incomingRecallCredited($this, $this->iban);
    Http::fake([
        FinventiTestKit::API . '/v3/cancellation-requests/88:respond' => Http::response(null, 200),
        FinventiTestKit::API . '/v1/cancellation-requests/88'         => Http::response(incomingRecallRequest('CANCELLATION_IN_PROGRESS')),
    ]);
    FinventiTestKit::webhook($this, incomingRecallWebhook())->assertOk();
    $case = incomingRecallCase();

    // Another operator is answering it right now.
    $lock = Cache::lock(SepaRecallService::answerLockKey($case), 30);
    expect($lock->get())->toBeTrue();

    expect(fn () => app(SepaRecallService::class)->answerIncoming($case, true, null, $this->admin))->toThrow(SepaRecallRefused::class)
        ->and(fn () => app(SepaRecallService::class)->answerIncoming($case, false, 'CUST', $this->admin))->toThrow(SepaRecallRefused::class)
        ->and(incomingRecallResponses())->toBe([])
        ->and(incomingRecallBalance($this->account))->toBe(14000);

    $lock->release();
    expect(app(SepaRecallService::class)->answerIncoming($case, true, null, $this->admin))->toBeTrue();
});

it('does not debit the customer when the recall was already answered at Finventi', function (): void {
    incomingRecallCredited($this, $this->iban);
    FinventiTestKit::webhook($this, incomingRecallWebhook())->assertOk();
    // The refusal made in the dashboard has not reached us: only the live
    // read of the request shows it.
    Http::fake([FinventiTestKit::API . '/v1/cancellation-requests/88' => Http::response(incomingRecallRequest('CANCELLATION_REFUSED'))]);

    expect(app(SepaRecallService::class)->answerIncoming(incomingRecallCase(), true, null, $this->admin))->toBeFalse()
        ->and(incomingRecallBalance($this->account))->toBe(14000)
        ->and(incomingRecallResponses())->toBe([])
        ->and(SepaException::query()->where('type', 'finventi_recall_answered_elsewhere')->count())->toBe(1);
});

it('warns the operator three business days before the answer is due', function (): void {
    $payment = incomingRecallCredited($this, $this->iban);
    FinventiTestKit::webhook($this, incomingRecallWebhook())->assertOk();
    Http::fake([FinventiTestKit::API . '/v1/cancellation-requests/88' => Http::response(['id' => 88, 'transactionId' => 901, 'direction' => 'INBOUND', 'reason' => 'FRAD', 'status' => 'CANCELLATION_IN_PROGRESS', 'sepaMessageId' => 'X'])]);

    $this->travelTo(now()->setDate(2026, 12, 30)->setTime(10, 0));
    $this->artisan('sepa:finventi-sync')->assertSuccessful();
    expect(SepaException::query()->where('type', 'finventi_recall_deadline')->count())->toBe(0);

    $this->travelTo(now()->setDate(2026, 12, 31)->setTime(10, 0));
    $this->artisan('sepa:finventi-sync')->assertSuccessful();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    $cases = SepaException::query()->where('type', 'finventi_recall_deadline')->get();
    expect($cases)->toHaveCount(1)
        ->and($cases->first()?->sepa_payment_id)->toBe($payment->id)
        ->and($cases->first()?->details['answer_by'] ?? null)->toBe('2027-01-06');
});

it('hands a return that failed after an accepted recall to the operator', function (): void {
    $payment = incomingRecallCredited($this, $this->iban);
    Http::fake([
        FinventiTestKit::API . '/v3/cancellation-requests/88:respond' => Http::response(null, 200),
        FinventiTestKit::API . '/v1/cancellation-requests/88'         => Http::response(incomingRecallRequest('CANCELLATION_IN_PROGRESS')),
    ]);
    FinventiTestKit::webhook($this, incomingRecallWebhook())->assertOk();
    app(SepaRecallService::class)->answerIncoming(incomingRecallCase(), true, null, $this->admin);
    FinventiTestKit::webhook($this, incomingRecallWebhook(['status' => 'CANCELLATION_COMPLETED']))->assertOk();

    // Finventi's documentation: when the return transaction fails, a
    // completed incoming cancellation goes back to "in progress".
    FinventiTestKit::webhook($this, incomingRecallWebhook(['status' => 'CANCELLATION_IN_PROGRESS']))->assertOk();
    FinventiTestKit::webhook($this, incomingRecallWebhook(['status' => 'CANCELLATION_IN_PROGRESS']))->assertOk();

    expect(SepaException::query()->where('type', 'finventi_recall_return_failed')->where('sepa_payment_id', $payment->id)->count())->toBe(1)
        // The customer was debited once; nothing more is taken.
        ->and(incomingRecallBalance($this->account))->toBe(10000);
});

it('keeps a recall that failed processing open for a later outcome', function (): void {
    $payment = incomingRecallCredited($this, $this->iban);
    Http::fake([
        FinventiTestKit::API . '/v3/cancellation-requests/88:respond' => Http::response(null, 200),
        FinventiTestKit::API . '/v1/cancellation-requests/88'         => Http::response(incomingRecallRequest('CANCELLATION_IN_PROGRESS')),
    ]);
    FinventiTestKit::webhook($this, incomingRecallWebhook())->assertOk();
    app(SepaRecallService::class)->answerIncoming(incomingRecallCase(), true, null, $this->admin);

    FinventiTestKit::webhook($this, incomingRecallWebhook(['status' => 'PROCESSING_FAILED']))->assertOk();
    expect(SepaException::query()->where('type', 'finventi_recall_return_failed')->where('sepa_payment_id', $payment->id)->count())->toBe(1);

    // Finventi reprocesses it after fixing the error.
    FinventiTestKit::webhook($this, incomingRecallWebhook(['status' => 'PAYMENT_RETURNED']))->assertOk();
    expect(SepaFinventiCancellation::query()->where('cancellation_id', 88)->value('status'))->toBe('PAYMENT_RETURNED');
});

it('tries a recall answer that failed again on the next delivery and on the sync', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                                    => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/cancellation-requests/89:respond' => Http::sequence()
            ->push(['message' => 'unavailable'], 503)
            ->push(['message' => 'unavailable'], 503)
            ->push(null, 200),
        FinventiTestKit::API . '/v1/cancellation-requests/89' => Http::response(incomingRecallRequest('CANCELLATION_IN_PROGRESS', 89, 999)),
    ]);

    FinventiTestKit::webhook($this, incomingRecallWebhook(['cancellationId' => 89, 'trxId' => 999]))->assertStatus(500);
    // Finventi delivers the same notice again.
    FinventiTestKit::webhook($this, incomingRecallWebhook(['cancellationId' => 89, 'trxId' => 999]))->assertStatus(500);
    expect(SepaFinventiCancellation::query()->where('cancellation_id', 89)->value('status'))->toBe('CANCELLATION_IN_PROGRESS');

    // The sync tries once more an hour later.
    $this->travel(61)->minutes();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    expect(incomingRecallResponses(89))->toHaveCount(3)
        ->and(SepaFinventiCancellation::query()->where('cancellation_id', 89)->value('status'))->toBe('REFUSING');
});

it('warns about every recall that is still open near its date, also one without a recall case', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                                    => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/cancellation-requests/89:respond' => Http::response(['message' => 'unavailable'], 503),
        FinventiTestKit::API . '/v1/cancellation-requests/89'         => Http::response(incomingRecallRequest('CANCELLATION_IN_PROGRESS', 89, 999)),
    ]);
    FinventiTestKit::webhook($this, incomingRecallWebhook(['cancellationId' => 89, 'trxId' => 999]))->assertStatus(500);

    $this->travelTo(now()->setDate(2026, 12, 31)->setTime(10, 0));
    $this->artisan('sepa:finventi-sync')->assertSuccessful();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    $cases = SepaException::query()->where('type', 'finventi_recall_deadline')->get();
    expect($cases)->toHaveCount(1)
        ->and($cases->first()?->sepa_payment_id)->toBeNull()
        ->and($cases->first()?->details['cancellation_id'] ?? null)->toBe(89)
        ->and((string) ($cases->first()?->details['note'] ?? ''))->not->toContain('recall case')
        ->and(SepaException::query()->where('type', 'recall_received')->count())->toBe(0);
});

it('refuses a recall of a payment already sent back with ARDT and the text every SEPA refusal needs', function (): void {
    $payment = incomingRecallCredited($this, $this->iban);
    SepaPayment::query()->whereKey($payment->id)->update(['status' => SepaPaymentStatus::Returned->value]);
    Http::fake([FinventiTestKit::API . '/v3/cancellation-requests/88:respond' => Http::response(null, 200)]);

    FinventiTestKit::webhook($this, incomingRecallWebhook())->assertOk();

    $responses = incomingRecallResponses();
    expect($responses)->toHaveCount(1)
        ->and($responses[0]['responseCode'] ?? null)->toBe('REJECTED')
        ->and($responses[0]['responseDetails']['rejectionReasonCode'] ?? null)->toBe('ARDT')
        ->and(mb_strlen((string) ($responses[0]['responseDetails']['additionalInformation'] ?? '')))->toBeGreaterThan(0);
});

it('counts the recall answer deadline in TARGET business days, skipping Good Friday and Easter Monday', function (): void {
    $received = Carbon::parse('2027-03-22 09:00:00');

    expect(FinventiCancellationSync::answerBy($received)->toDateString())->toBe('2027-04-14');
});

it('refuses a recall of a payment we rejected and never settled with NOOR', function (): void {
    $payment = incomingRecallCredited($this, $this->iban);
    SepaPayment::query()->whereKey($payment->id)->update(['status' => SepaPaymentStatus::Rejected->value]);
    Http::fake([FinventiTestKit::API . '/v3/cancellation-requests/88:respond' => Http::response(null, 200)]);

    FinventiTestKit::webhook($this, incomingRecallWebhook())->assertOk();

    $responses = incomingRecallResponses();
    expect($responses)->toHaveCount(1)
        ->and($responses[0]['responseDetails']['rejectionReasonCode'] ?? null)->toBe('NOOR')
        ->and(mb_strlen((string) ($responses[0]['responseDetails']['additionalInformation'] ?? '')))->toBeGreaterThan(0);
});

it('leaves a recall of a payment that is not SEPA to the operator and never answers it', function (): void {
    Http::fake([FinventiTestKit::TOKEN_URL => FinventiTestKit::token()]);

    foreach (['SWIFT', 'T2'] as $i => $schema) {
        FinventiTestKit::webhook($this, incomingRecallWebhook(['cancellationId' => 95 + $i, 'trxId' => 990 + $i, 'schema' => $schema]))->assertOk();
        FinventiTestKit::webhook($this, incomingRecallWebhook(['cancellationId' => 95 + $i, 'trxId' => 990 + $i, 'schema' => $schema]))->assertOk();
    }

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), ':respond'));
    $cases = SepaException::query()->where('type', 'finventi_recall_not_sepa')->get();
    expect($cases)->toHaveCount(2)
        ->and($cases->pluck('details.schema')->sort()->values()->all())->toBe(['SWIFT', 'T2']);
});

<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Exceptions\SepaRecallRefused;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaFinventiCancellation;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Domain\Sepa\Services\SepaRecallService;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\TestCase;
use Tests\Support\FinventiTestKit;
use Tests\Support\LedgerBalances;

/*
 * Recalls of payments we sent, through Finventi's cancellation requests. The
 * operator recalls a settled payment; Finventi passes the recall to the
 * other bank, and its answer comes back through the cancellation webhook.
 * An accepted recall brings the money back as a payment return.
 */

beforeEach(function (): void {
    FinventiTestKit::enable();
    Http::preventStrayRequests();
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');
    $this->freezeTime();
    Http::fake([
        FinventiTestKit::API . '/v3/payments?*direction=INBOUND*' => Http::response(['data' => [], 'meta' => ['nextPageToken' => null]]),
    ]);
});

/**
 * An outgoing payment of 25.00 that Finventi created as payment 555 and then
 * reported completed.
 */
function recallSettledPayment(TestCase $test, User $user, Account $account): SepaPayment
{
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => Http::response(FinventiTestKit::payment(['id' => 555]), 201),
    ]);

    $payment = app(SepaPaymentService::class)->send($user, new OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: 'Hans Muster',
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '25.00',
        remittanceInfo: null,
        idempotencyKey: 'recall-1',
    ));
    FinventiTestKit::webhook($test, FinventiTestKit::notification(['trx_id' => 555, 'status' => 'Completed', 'end_to_end_id' => $payment->end_to_end_id]))->assertOk();

    $payment->refresh();
    expect($payment->status)->toBe(SepaPaymentStatus::Settled);

    return $payment;
}

/**
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function recallWebhook(array $overrides = []): array
{
    return array_replace(['cancellationId' => 77, 'trxId' => 555, 'direction' => 'OUTBOUND', 'schema' => 'SEPA', 'reason' => 'DUPL', 'status' => 'CANCELLATION_IN_PROGRESS'], $overrides);
}

function recallBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

it('sends the operator recall of a settled payment to Finventi', function (): void {
    $payment = recallSettledPayment($this, $this->user, $this->account);
    Http::fake([FinventiTestKit::API . '/v3/payments/cancellations' => Http::response(['results' => [['paymentId' => 555, 'status' => 'ACCEPTED']]])]);

    app(SepaRecallService::class)->recallOutgoing($payment, 'DUPL', $this->admin);

    Http::assertSent(fn (Request $request): bool => $request->url() === FinventiTestKit::API . '/v3/payments/cancellations'
        && $request->method() === 'POST'
        && $request->data() === ['reason' => 'DUPL', 'paymentIds' => [555]]);
    expect($payment->refresh()->metadata['recall']['reason'] ?? null)->toBe('DUPL')
        ->and($payment->status)->toBe(SepaPaymentStatus::Settled);
});

it('takes the recall back when Finventi refuses it', function (): void {
    $payment = recallSettledPayment($this, $this->user, $this->account);
    Http::fake([FinventiTestKit::API . '/v3/payments/cancellations' => Http::response(['results' => [['paymentId' => 555, 'status' => 'REJECTED', 'error' => 'Cancellation already in progress']]])]);

    expect(fn () => app(SepaRecallService::class)->recallOutgoing($payment, 'DUPL', $this->admin))->toThrow(SepaRecallRefused::class);

    expect($payment->refresh()->metadata['recall'] ?? null)->toBeNull();
});

it('keeps a recall whose answer was lost and finds it at Finventi later', function (): void {
    $payment = recallSettledPayment($this, $this->user, $this->account);
    Http::fake([
        FinventiTestKit::API . '/v3/payments/cancellations'                   => fn () => throw new ConnectionException('timed out'),
        FinventiTestKit::API . '/v2/cancellation-requests?transactionId=555*' => Http::response(['meta' => ['amount' => 1, 'limit' => 100, 'offset' => 0], 'result' => [
            ['id' => 77, 'transactionId' => 555, 'direction' => 'OUTBOUND', 'method' => 'SEPA', 'reason' => 'DUPL', 'status' => 'CANCELLATION_IN_PROGRESS', 'type' => 'CANCELLATION', 'sepaMessageId' => 'X'],
        ]]),
    ]);

    app(SepaRecallService::class)->recallOutgoing($payment, 'DUPL', $this->admin);
    expect($payment->refresh()->metadata['recall']['case_id'] ?? null)->not->toBeNull();

    $this->travel(5)->minutes();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    $row = SepaFinventiCancellation::query()->where('cancellation_id', 77)->first();
    expect($row?->status)->toBe('CANCELLATION_IN_PROGRESS')
        ->and($row?->sepa_payment_uuid)->toBe($payment->uuid);
});

it('hands a lost recall that Finventi does not know to the operator after an hour', function (): void {
    $payment = recallSettledPayment($this, $this->user, $this->account);
    Http::fake([
        FinventiTestKit::API . '/v3/payments/cancellations'                   => fn () => throw new ConnectionException('timed out'),
        FinventiTestKit::API . '/v2/cancellation-requests?transactionId=555*' => Http::response(['meta' => ['amount' => 0, 'limit' => 100, 'offset' => 0], 'result' => []]),
    ]);
    app(SepaRecallService::class)->recallOutgoing($payment, 'DUPL', $this->admin);

    $this->travel(5)->minutes();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();
    expect(SepaException::query()->where('type', 'finventi_recall_unconfirmed')->count())->toBe(0);

    $this->travel(61)->minutes();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();
    $this->travel(5)->minutes();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    expect(SepaException::query()->where('type', 'finventi_recall_unconfirmed')->where('sepa_payment_id', $payment->id)->count())->toBe(1);
});

it('records an accepted recall and books the money once it comes back', function (): void {
    $payment = recallSettledPayment($this, $this->user, $this->account);
    Http::fake([
        FinventiTestKit::API . '/v3/payments/cancellations' => Http::response(['results' => [['paymentId' => 555, 'status' => 'ACCEPTED']]]),
        FinventiTestKit::API . '/v3/payments/556'           => Http::response(FinventiTestKit::payment([
            'id'               => 556,
            'type'             => 'PAYMENT_RETURN',
            'direction'        => 'INBOUND',
            'status'           => 'COMPLETED',
            'parentPaymentId'  => 555,
            'instructedAmount' => 2500,
            'originReasonCode' => 'FOCR',
        ])),
    ]);
    app(SepaRecallService::class)->recallOutgoing($payment, 'DUPL', $this->admin);
    expect(recallBalance($this->account))->toBe(7500);

    FinventiTestKit::webhook($this, recallWebhook())->assertOk();
    FinventiTestKit::webhook($this, recallWebhook(['status' => 'RETURNING']))->assertOk();

    expect($payment->refresh()->metadata['recall']['outcome'] ?? null)->toBe('accepted')
        ->and($payment->status)->toBe(SepaPaymentStatus::Settled)
        ->and(recallBalance($this->account))->toBe(7500);

    FinventiTestKit::webhook($this, FinventiTestKit::notification(['trx_id' => 556, 'type' => 'Payment return', 'direction' => 'INBOUND', 'status' => 'Completed', 'amount' => 2500]))->assertOk();
    FinventiTestKit::webhook($this, recallWebhook(['status' => 'PAYMENT_RETURNED']))->assertOk();
    // A late notice of an earlier status changes nothing.
    FinventiTestKit::webhook($this, recallWebhook(['status' => 'CANCELLATION_IN_PROGRESS']))->assertOk();

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Returned)
        ->and(recallBalance($this->account))->toBe(10000)
        ->and(SepaFinventiCancellation::query()->where('cancellation_id', 77)->value('status'))->toBe('PAYMENT_RETURNED');
});

it('records a refused recall with the other bank\'s reason', function (): void {
    $payment = recallSettledPayment($this, $this->user, $this->account);
    Http::fake([
        FinventiTestKit::API . '/v3/payments/cancellations'   => Http::response(['results' => [['paymentId' => 555, 'status' => 'ACCEPTED']]]),
        FinventiTestKit::API . '/v1/cancellation-requests/77' => Http::response(['id' => 77, 'transactionId' => 555, 'direction' => 'OUTBOUND', 'reason' => 'DUPL', 'status' => 'CANCELLATION_REFUSED', 'rejectionReason' => 'CUST', 'sepaMessageId' => 'X']),
    ]);
    app(SepaRecallService::class)->recallOutgoing($payment, 'DUPL', $this->admin);

    FinventiTestKit::webhook($this, recallWebhook(['status' => 'CANCELLATION_REFUSED']))->assertOk();
    FinventiTestKit::webhook($this, recallWebhook(['status' => 'CANCELLATION_REFUSED']))->assertOk();

    expect($payment->refresh()->metadata['recall']['outcome'] ?? null)->toBe('refused')
        ->and($payment->metadata['recall']['answer_reason'] ?? null)->toBe('CUST')
        ->and($payment->status)->toBe(SepaPaymentStatus::Settled)
        ->and(recallBalance($this->account))->toBe(7500);
});

it('hands a recall Finventi could not process to the operator once', function (): void {
    $payment = recallSettledPayment($this, $this->user, $this->account);
    Http::fake([FinventiTestKit::API . '/v3/payments/cancellations' => Http::response(['results' => [['paymentId' => 555, 'status' => 'ACCEPTED']]])]);
    app(SepaRecallService::class)->recallOutgoing($payment, 'DUPL', $this->admin);

    FinventiTestKit::webhook($this, recallWebhook(['status' => 'PROCESSING_FAILED']))->assertOk();
    FinventiTestKit::webhook($this, recallWebhook(['status' => 'PROCESSING_FAILED']))->assertOk();

    expect(SepaException::query()->where('type', 'finventi_recall_failed')->where('sepa_payment_id', $payment->id)->count())->toBe(1);
});

it('refuses a cancellation webhook without a valid signature', function (): void {
    $body = (string) json_encode(recallWebhook());
    $headers = FinventiTestKit::signedHeaders($body);
    $headers['finventi-signature-1'] = base64_encode('forged');

    $this->call('POST', FinventiTestKit::WEBHOOK_PATH, [], [], [], FinventiTestKit::server($headers), $body)->assertStatus(401);

    expect(SepaFinventiCancellation::query()->count())->toBe(0);
});

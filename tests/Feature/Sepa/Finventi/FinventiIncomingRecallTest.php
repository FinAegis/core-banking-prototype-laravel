<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaFinventiCancellation;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaRecallService;
use App\Models\User;
use Illuminate\Http\Client\Request;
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

    $payment = SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('message_id', 'FNV901')->firstOrFail();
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
        ->and(SepaFinventiCancellation::query()->where('cancellation_id', 88)->first()?->answer_by?->toDateString())->toBe('2027-01-04')
        ->and(incomingRecallResponses())->toBe([]);
});

it('sends the money back once when the operator accepts the recall', function (): void {
    $payment = incomingRecallCredited($this, $this->iban);
    Http::fake([FinventiTestKit::API . '/v3/cancellation-requests/88:respond' => Http::response(null, 200)]);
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

it('takes a conflict answer as already answered when Finventi confirms it', function (): void {
    incomingRecallCredited($this, $this->iban);
    Http::fake([
        FinventiTestKit::API . '/v3/cancellation-requests/88:respond' => Http::response(['message' => 'already responded'], 409),
        FinventiTestKit::API . '/v1/cancellation-requests/88'         => Http::response(['id' => 88, 'transactionId' => 901, 'direction' => 'INBOUND', 'reason' => 'FRAD', 'status' => 'REFUSING', 'sepaMessageId' => 'X']),
    ]);
    FinventiTestKit::webhook($this, incomingRecallWebhook())->assertOk();

    expect(app(SepaRecallService::class)->answerIncoming(incomingRecallCase(), false, 'CUST', $this->admin))->toBeTrue()
        ->and(incomingRecallCase()->status)->not->toBe(SepaException::OPEN);
});

it('does not debit the customer when the recall was already answered at Finventi', function (): void {
    incomingRecallCredited($this, $this->iban);
    Http::fake([FinventiTestKit::API . '/v1/cancellation-requests/88' => Http::response(['id' => 88, 'transactionId' => 901, 'direction' => 'INBOUND', 'reason' => 'FRAD', 'status' => 'CANCELLATION_REFUSED', 'sepaMessageId' => 'X'])]);
    FinventiTestKit::webhook($this, incomingRecallWebhook())->assertOk();
    FinventiTestKit::webhook($this, incomingRecallWebhook(['status' => 'CANCELLATION_REFUSED']))->assertOk();

    expect(app(SepaRecallService::class)->answerIncoming(incomingRecallCase(), true, null, $this->admin))->toBeFalse()
        ->and(incomingRecallBalance($this->account))->toBe(14000)
        ->and(incomingRecallResponses())->toBe([])
        ->and(SepaException::query()->where('type', 'finventi_recall_answered_elsewhere')->count())->toBe(1);
});

it('warns the operator three business days before the answer is due', function (): void {
    $payment = incomingRecallCredited($this, $this->iban);
    FinventiTestKit::webhook($this, incomingRecallWebhook())->assertOk();
    Http::fake([FinventiTestKit::API . '/v1/cancellation-requests/88' => Http::response(['id' => 88, 'transactionId' => 901, 'direction' => 'INBOUND', 'reason' => 'FRAD', 'status' => 'CANCELLATION_IN_PROGRESS', 'sepaMessageId' => 'X'])]);

    $this->travelTo(now()->setDate(2026, 12, 29)->setTime(10, 0));
    $this->artisan('sepa:finventi-sync')->assertSuccessful();
    expect(SepaException::query()->where('type', 'finventi_recall_deadline')->count())->toBe(0);

    $this->travelTo(now()->setDate(2026, 12, 30)->setTime(10, 0));
    $this->artisan('sepa:finventi-sync')->assertSuccessful();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    $cases = SepaException::query()->where('type', 'finventi_recall_deadline')->get();
    expect($cases)->toHaveCount(1)
        ->and($cases->first()?->sepa_payment_id)->toBe($payment->id)
        ->and($cases->first()?->details['answer_by'] ?? null)->toBe('2027-01-04');
});

it('hands a return that failed after an accepted recall to the operator', function (): void {
    $payment = incomingRecallCredited($this, $this->iban);
    Http::fake([
        FinventiTestKit::API . '/v3/cancellation-requests/88:respond' => Http::response(null, 200),
        FinventiTestKit::API . '/v1/cancellation-requests/88'         => Http::response(['id' => 88, 'transactionId' => 901, 'direction' => 'INBOUND', 'reason' => 'FRAD', 'status' => 'CANCELLATION_IN_PROGRESS', 'sepaMessageId' => 'X']),
    ]);
    FinventiTestKit::webhook($this, incomingRecallWebhook())->assertOk();
    app(SepaRecallService::class)->answerIncoming(incomingRecallCase(), true, null, $this->admin);

    // Finventi moves the request back when the return could not be made.
    FinventiTestKit::webhook($this, incomingRecallWebhook(['status' => 'CANCELLATION_IN_PROGRESS']))->assertOk();
    FinventiTestKit::webhook($this, incomingRecallWebhook(['status' => 'CANCELLATION_IN_PROGRESS']))->assertOk();

    expect(SepaException::query()->where('type', 'finventi_recall_return_failed')->where('sepa_payment_id', $payment->id)->count())->toBe(1)
        // The customer was debited once; nothing more is taken.
        ->and(incomingRecallBalance($this->account))->toBe(10000);
});

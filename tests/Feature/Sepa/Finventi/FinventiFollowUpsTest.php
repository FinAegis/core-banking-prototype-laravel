<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Finventi\FinventiIds;
use App\Domain\Sepa\Finventi\FinventiInstantClock;
use App\Domain\Sepa\Finventi\FinventiNotice;
use App\Domain\Sepa\Finventi\FinventiStatusSync;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaFinventiTransaction;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\FinventiTestKit;
use Tests\Support\LedgerBalances;

/*
 * The five items the review of the first Finventi change left for later:
 * the scheme of a received payment, a return that matches nothing, when a
 * received instant payment is credited, one Finventi id per tenant, and the
 * five-second limit for answering an instant payment.
 */

beforeEach(function (): void {
    FinventiTestKit::enable();
    Http::preventStrayRequests();
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
    $this->iban = app(IbanAllocator::class)->forAccount($this->account)->value();
});

function followUpBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

function followUpIncoming(string $messageId): ?SepaPayment
{
    return SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('message_id', $messageId)->first();
}

it('hands a received payment that is not SEPA to the operator and does not book it', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/960' => Http::response(FinventiTestKit::payment([
            'id'               => 960,
            'direction'        => 'INBOUND',
            'scheme'           => 'SWIFT',
            'status'           => 'COMPLETED',
            'instructedAmount' => 1234,
            'creditor'         => ['name' => 'Ona Onaite', 'account' => ['iban' => $this->iban], 'agent' => ['bic' => 'FINALT21XXX']],
        ])),
    ]);
    $payload = FinventiTestKit::notification(['trx_id' => 960, 'direction' => 'INBOUND', 'status' => 'Completed', 'amount' => 1234, 'method' => 'SWIFT']);

    FinventiTestKit::webhook($this, $payload)->assertOk();
    FinventiTestKit::webhook($this, $payload)->assertOk();

    $cases = SepaException::query()->where('type', 'finventi_not_sepa')->get();
    expect(followUpIncoming(FinventiIds::incomingMessageId(960)))->toBeNull()
        ->and($cases)->toHaveCount(1)
        ->and($cases->first()?->details['finventi_id'] ?? null)->toBe(960)
        ->and($cases->first()?->details['scheme'] ?? null)->toBe('SWIFT')
        ->and(followUpBalance($this->account))->toBe(10000);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_starts_with($request->url(), FinventiTestKit::API));
});

it('opens one operator case for a payment return that matches none of our payments', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/961' => Http::response(FinventiTestKit::payment([
            'id'               => 961,
            'type'             => 'PAYMENT_RETURN',
            'direction'        => 'INBOUND',
            'status'           => 'COMPLETED',
            'parentPaymentId'  => 99999,
            'instructedAmount' => 700,
            'originReasonCode' => 'AC04',
        ])),
    ]);
    $payload = FinventiTestKit::notification(['trx_id' => 961, 'type' => 'Payment return', 'direction' => 'INBOUND', 'status' => 'Completed', 'amount' => 700]);

    FinventiTestKit::webhook($this, $payload)->assertOk();
    FinventiTestKit::webhook($this, $payload)->assertOk();

    $cases = SepaException::query()->where('type', 'finventi_return_unmatched')->get();
    expect($cases)->toHaveCount(1)
        ->and($cases->first()?->details)->toMatchArray(['finventi_id' => 961, 'parent_finventi_id' => 99999, 'amount_cents' => 700]);
});

it('opens one operator case for an outgoing payment that we did not send', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/963' => Http::response(FinventiTestKit::payment([
            'id'               => 963,
            'direction'        => 'OUTBOUND',
            'status'           => 'COMPLETED',
            'endToEndId'       => 'E2E-NOT-OURS',
            'instructedAmount' => 1200,
        ])),
    ]);
    $payload = FinventiTestKit::notification(['trx_id' => 963, 'end_to_end_id' => 'E2E-NOT-OURS', 'direction' => 'OUTBOUND', 'status' => 'Completed', 'amount' => 1200]);

    FinventiTestKit::webhook($this, $payload)->assertOk();
    FinventiTestKit::webhook($this, $payload)->assertOk();

    $cases = SepaException::query()->where('type', 'finventi_outgoing_unmatched')->get();
    expect($cases)->toHaveCount(1)
        ->and($cases->first()?->sepa_payment_id)->toBeNull()
        ->and($cases->first()?->details)->toMatchArray(['finventi_id' => 963, 'end_to_end_id' => 'E2E-NOT-OURS', 'amount_cents' => 1200, 'status' => 'COMPLETED'])
        ->and(followUpBalance($this->account))->toBe(10000);
});

it('credits a received instant payment only when Finventi reports it completed', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/962' => Http::response(FinventiTestKit::payment([
            'id'               => 962,
            'direction'        => 'INBOUND',
            'scheme'           => 'SEPA_INST',
            'status'           => 'PENDING_CONFIRMATION',
            'instructedAmount' => 500,
            'endToEndId'       => 'THEIR-E2E-962',
            'debtor'           => ['name' => 'Jonas Jonaitis', 'account' => ['iban' => 'DE89370400440532013000'], 'agent' => ['bic' => 'COBADEFFXXX']],
            'creditor'         => ['name' => 'Ona Onaite', 'account' => ['iban' => $this->iban], 'agent' => ['bic' => 'FINALT21XXX']],
        ])),
        FinventiTestKit::API . '/v1/transactions/962/response' => Http::response(null, 200),
    ]);
    $base = ['trx_id' => 962, 'direction' => 'INBOUND', 'method' => 'INST', 'amount' => 500, 'end_to_end_id' => 'THEIR-E2E-962'];

    FinventiTestKit::webhook($this, FinventiTestKit::notification($base + ['status' => 'Pending confirmation']))->assertOk();

    // Accepted, but not settled yet: nothing is on the customer's balance.
    Http::assertSent(fn (Request $request): bool => $request->url() === FinventiTestKit::API . '/v1/transactions/962/response'
        && $request->data() === ['response' => 'ACCEPT']);
    expect(followUpIncoming(FinventiIds::incomingMessageId(962))?->status)->toBe(SepaPaymentStatus::Received)
        ->and(followUpBalance($this->account))->toBe(10000);

    FinventiTestKit::webhook($this, FinventiTestKit::notification($base + ['status' => 'Accepted']))->assertOk();
    expect(followUpBalance($this->account))->toBe(10000);

    FinventiTestKit::webhook($this, FinventiTestKit::notification($base + ['status' => 'Completed']))->assertOk();
    FinventiTestKit::webhook($this, FinventiTestKit::notification($base + ['status' => 'Completed']))->assertOk();

    expect(followUpIncoming(FinventiIds::incomingMessageId(962))?->status)->toBe(SepaPaymentStatus::Credited)
        ->and(followUpBalance($this->account))->toBe(10500);
    // One acceptance only, however many notices arrived.
    expect(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/v1/transactions/962/response')))->toHaveCount(1);
});

it('hands an accepted instant payment that never settles to the operator', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments?*'   => Http::response(['data' => [], 'meta' => ['nextPageToken' => null]]),
        FinventiTestKit::API . '/v3/payments/963' => Http::response(FinventiTestKit::payment([
            'id'               => 963,
            'direction'        => 'INBOUND',
            'scheme'           => 'SEPA_INST',
            'status'           => 'PENDING_CONFIRMATION',
            'instructedAmount' => 500,
            'creditor'         => ['name' => 'Ona Onaite', 'account' => ['iban' => $this->iban], 'agent' => ['bic' => 'FINALT21XXX']],
        ])),
        FinventiTestKit::API . '/v1/transactions/963/response' => Http::response(null, 200),
    ]);
    $this->freezeTime();

    FinventiTestKit::webhook($this, FinventiTestKit::notification(['trx_id' => 963, 'direction' => 'INBOUND', 'method' => 'INST', 'status' => 'Pending confirmation', 'amount' => 500]))
        ->assertOk();

    $this->travel(31)->minutes();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    $payment = followUpIncoming(FinventiIds::incomingMessageId(963));
    assert($payment instanceof SepaPayment);
    expect(SepaException::query()->where('type', 'finventi_instant_not_settled')->where('sepa_payment_id', $payment->id)->count())->toBe(1)
        ->and($payment->status)->toBe(SepaPaymentStatus::Received)
        ->and(followUpBalance($this->account))->toBe(10000);
});

it('keeps the same Finventi id apart for two tenants', function (): void {
    Http::fake([FinventiTestKit::TOKEN_URL => FinventiTestKit::token()]);
    $sync = app(FinventiStatusSync::class);

    $sync->apply(FinventiNotice::fromPayment(FinventiTestKit::payment(['id' => 4300, 'status' => 'COMPLETED'])));

    config(['sepa.finventi.tenant_id' => 'tenant2']);
    $sync->apply(FinventiNotice::fromPayment(FinventiTestKit::payment(['id' => 4300, 'status' => 'ACCEPTED'])));

    $rows = SepaFinventiTransaction::query()->withoutGlobalScopes()->where('finventi_id', 4300)->orderBy('id')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('status')->all())->toBe(['COMPLETED', 'ACCEPTED'])
        ->and($rows->pluck('tenant_key')->all())->toBe(['sandbox:tenant1', 'sandbox:tenant2'])
        // Each tenant sees only its own row.
        ->and(SepaFinventiTransaction::query()->where('finventi_id', 4300)->value('status'))->toBe('ACCEPTED');
});

it('splits the five seconds for an instant answer between reading the payment and answering it', function (): void {
    config(['sepa.finventi.instant_budget_seconds' => 4.0, 'sepa.finventi.timeout_seconds' => 20]);
    $now = 100.0;
    $clock = new FinventiInstantClock(function () use (&$now): float {
        return $now;
    });

    $clock->start();
    // Reading the payment leaves a second for the decision and the answer.
    expect($clock->secondsLeft(reserve: 1.0))->toBe(3.0);

    $now = 102.5;
    expect($clock->secondsLeft())->toBe(1.5)
        ->and($clock->isLate())->toBeFalse();

    // Even with no time left, a call still gets a short moment rather than none.
    $now = 105.5;
    expect($clock->secondsLeft())->toBe(0.5)
        ->and($clock->isLate())->toBeTrue();
});

it('reports an instant answer that took longer than Finventi allows', function (): void {
    $times = [100.0, 100.2, 106.0];
    app()->instance(FinventiInstantClock::class, new FinventiInstantClock(function () use (&$times): float {
        return count($times) > 1 ? (float) array_shift($times) : (float) $times[0];
    }));
    $log = Log::spy();
    Http::fake([
        FinventiTestKit::TOKEN_URL                => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/964' => Http::response(FinventiTestKit::payment([
            'id'               => 964,
            'direction'        => 'INBOUND',
            'scheme'           => 'SEPA_INST',
            'status'           => 'PENDING_CONFIRMATION',
            'instructedAmount' => 500,
            'creditor'         => ['name' => 'Ona Onaite', 'account' => ['iban' => $this->iban], 'agent' => ['bic' => 'FINALT21XXX']],
        ])),
        FinventiTestKit::API . '/v1/transactions/964/response' => Http::response(null, 200),
    ]);

    FinventiTestKit::webhook($this, FinventiTestKit::notification(['trx_id' => 964, 'direction' => 'INBOUND', 'method' => 'INST', 'status' => 'Pending confirmation', 'amount' => 500]))
        ->assertOk();

    $log->shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'took longer than Finventi allows'))->once();
});

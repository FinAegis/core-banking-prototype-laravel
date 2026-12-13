<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaFinventiTransaction;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FinventiTestKit;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    FinventiTestKit::enable();
    Http::preventStrayRequests();
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
    $this->freezeTime();
});

function finventiSyncSend(User $user, Account $account, SepaScheme $scheme = SepaScheme::Sct): SepaPayment
{
    return app(SepaPaymentService::class)->send($user, new OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: 'Hans Muster',
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '25.00',
        remittanceInfo: null,
        idempotencyKey: 'sync-' . $scheme->value,
        scheme: $scheme,
    ));
}

function finventiSyncBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

/** @return list<string> */
function finventiCreateKeys(): array
{
    return array_values(Http::recorded(fn (Request $request): bool => $request->url() === FinventiTestKit::API . '/v3/payments/sepa')
        ->map(fn (array $pair): string => (string) ($pair[0]->header('Idempotency-Key')[0] ?? ''))
        ->all());
}

it('reads the status of a payment Finventi knows and applies it', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => Http::response(FinventiTestKit::payment(['id' => 555]), 201),
        FinventiTestKit::API . '/v3/payments/555'  => Http::response(FinventiTestKit::payment(['id' => 555, 'status' => 'COMPLETED'])),
    ]);
    $payment = finventiSyncSend($this->user, $this->account);

    // Too young: nothing is asked yet.
    $this->artisan('sepa:finventi-sync')->assertSuccessful();
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/v3/payments/555'));

    $this->travel(3)->minutes();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Settled);
});

it('finds a payment whose create answer was lost and applies its status', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => fn () => throw new ConnectionException('timed out'),
        FinventiTestKit::API . '/v3/payments?*'    => function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return Http::response(['data' => [[
                'id'         => 777,
                'type'       => 'PAYMENT',
                'direction'  => 'OUTBOUND',
                'scheme'     => 'SEPA_CT',
                'status'     => 'COMPLETED',
                'amount'     => 2500,
                'currency'   => 'EUR',
                'endToEndId' => $query['endToEndId'] ?? '',
                'createdAt'  => '2026-12-13T10:00:00Z',
                'debtor'     => [],
                'creditor'   => [],
                'metadata'   => [],
            ]], 'meta' => []]);
        },
    ]);
    $payment = finventiSyncSend($this->user, $this->account);
    expect($payment->status)->toBe(SepaPaymentStatus::Submitted);

    $this->travel(3)->minutes();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/v3/payments?')
        && str_contains($request->url(), 'endToEndId=' . $payment->end_to_end_id)
        && str_contains($request->url(), 'direction=OUTBOUND'));
    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Settled)
        ->and(SepaFinventiTransaction::query()->where('finventi_id', 777)->value('sepa_payment_uuid'))->toBe($payment->uuid);
});

it('sends an ordinary transfer that Finventi never received again with the same idempotency key', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => Http::sequence()
            ->pushResponse(Http::response('gateway timeout', 504))
            ->push(FinventiTestKit::payment(['id' => 778]), 201),
        FinventiTestKit::API . '/v3/payments?*' => Http::response(['data' => [], 'meta' => []]),
    ]);
    $payment = finventiSyncSend($this->user, $this->account);

    $this->travel(3)->minutes();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    $keys = finventiCreateKeys();
    expect($keys)->toHaveCount(2)
        ->and($keys[0])->toBe($keys[1])
        ->and($payment->fresh()?->status)->toBe(SepaPaymentStatus::Submitted)
        ->and(SepaFinventiTransaction::query()->where('finventi_id', 778)->value('sepa_payment_uuid'))->toBe($payment->uuid)
        ->and(finventiSyncBalance($this->account))->toBe(7500);
});

it('refunds an ordinary transfer when the repeated send is refused', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => Http::sequence()
            ->pushResponse(Http::response('gateway timeout', 504))
            ->push(['code' => 'VALIDATION_ERROR'], 400),
        FinventiTestKit::API . '/v3/payments?*' => Http::response(['data' => [], 'meta' => []]),
    ]);
    $payment = finventiSyncSend($this->user, $this->account);

    $this->travel(3)->minutes();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($payment->fresh()?->reason_code)->toBe('NOT_SENT')
        ->and(finventiSyncBalance($this->account))->toBe(10000);
});

it('hands an old unresolved transfer to the operator instead of sending it again', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => Http::response('gateway timeout', 504),
        FinventiTestKit::API . '/v3/payments?*'    => Http::response(['data' => [], 'meta' => []]),
    ]);
    $payment = finventiSyncSend($this->user, $this->account);

    $this->travel(25)->hours();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    expect(finventiCreateKeys())->toHaveCount(1)
        ->and($payment->fresh()?->status)->toBe(SepaPaymentStatus::Submitted)
        ->and(SepaException::query()->where('type', 'finventi_unresolved')->where('sepa_payment_id', $payment->id)->count())->toBe(1);
});

it('keeps an unknown instant payment unknown while Finventi does not know it, and never sends it again', function (): void {
    $creates = 0;
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => function () use (&$creates) {
            $creates++;

            throw new ConnectionException('timed out');
        },
        FinventiTestKit::API . '/v3/payments?*' => Http::sequence()
            ->push(['data' => [], 'meta' => []])
            ->push(['data' => [[
                'id'     => 779, 'type' => 'PAYMENT', 'direction' => 'OUTBOUND', 'scheme' => 'SEPA_INST', 'status' => 'REJECTED',
                'amount' => 2500, 'currency' => 'EUR', 'endToEndId' => '', 'createdAt' => '2026-12-13T10:00:00Z',
                'debtor' => [], 'creditor' => [], 'metadata' => [],
            ]], 'meta' => []]),
    ]);
    $payment = finventiSyncSend($this->user, $this->account, SepaScheme::SctInst);

    $this->travel(20)->seconds();
    $this->artisan('sepa:instant-deadlines')->assertSuccessful();

    // Not found yet: the payment stays unknown and is never sent again.
    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Unknown)
        ->and($creates)->toBe(1);

    $this->travel(61)->seconds();
    $this->artisan('sepa:instant-deadlines')->assertSuccessful();

    // The search answer names another end-to-end id, so it is not ours.
    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Unknown);
});

it('settles an unknown instant payment that the status inquiry finds completed', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => fn () => throw new ConnectionException('timed out'),
        FinventiTestKit::API . '/v3/payments?*'    => function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return Http::response(['data' => [[
                'id'     => 780, 'type' => 'PAYMENT', 'direction' => 'OUTBOUND', 'scheme' => 'SEPA_INST', 'status' => 'COMPLETED',
                'amount' => 2500, 'currency' => 'EUR', 'endToEndId' => $query['endToEndId'] ?? '', 'createdAt' => '2026-12-13T10:00:00Z',
                'debtor' => [], 'creditor' => [], 'metadata' => [],
            ]], 'meta' => []]);
        },
    ]);
    $payment = finventiSyncSend($this->user, $this->account, SepaScheme::SctInst);

    $this->travel(20)->seconds();
    $this->artisan('sepa:instant-deadlines')->assertSuccessful();

    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Settled)
        ->and(finventiSyncBalance($this->account))->toBe(7500);
});

<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Models\Account;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Finventi\FinventiIds;
use App\Domain\Sepa\Finventi\FinventiNotice;
use App\Domain\Sepa\Finventi\FinventiStatusSync;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaFinventiTransaction;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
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

    // The list of received payments that the sync reads on every run. It is
    // empty unless a test puts payments in it. Stubs accumulate and the first
    // match wins, so this one answers before any broader stub of a test.
    $this->inbound = [];
    Http::fake([
        FinventiTestKit::API . '/v3/payments?*direction=INBOUND*' => fn () => Http::response(['data' => $this->inbound, 'meta' => ['nextPageToken' => null]]),
    ]);
});

function finventiSyncSend(User $user, Account $account, SepaScheme $scheme = SepaScheme::Sct, ?string $key = null): SepaPayment
{
    return app(SepaPaymentService::class)->send($user, new OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: 'Hans Muster',
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '25.00',
        remittanceInfo: null,
        idempotencyKey: $key ?? 'sync-' . $scheme->value,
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

it('never sends an instant payment again, however long Finventi does not know it', function (): void {
    $creates = 0;
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => function () use (&$creates) {
            $creates++;

            return Http::response('gateway timeout', 504);
        },
        FinventiTestKit::API . '/v3/payments?*' => Http::response(['data' => [], 'meta' => []]),
    ]);
    $payment = finventiSyncSend($this->user, $this->account, SepaScheme::SctInst);
    expect($payment->fresh()?->status)->toBeIn([SepaPaymentStatus::Submitted, SepaPaymentStatus::Unknown]);

    $this->travel(3)->minutes();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();
    $this->travel(25)->hours();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    // The search ran, so the sync did look for it, but the only create call
    // is the original one.
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'direction=OUTBOUND'));
    expect($creates)->toBe(1)
        ->and(finventiSyncBalance($this->account))->toBe(7500);
});

it('reaches every waiting payment when more are waiting than one run takes', function (): void {
    config(['sepa.finventi.sync_batch_size' => 2]);
    $ids = [801, 802, 803];
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => function () use (&$ids) {
            return Http::response(FinventiTestKit::payment(['id' => array_shift($ids), 'status' => 'ACCEPTED']), 201);
        },
        FinventiTestKit::API . '/v3/payments/80*' => function (Request $request) {
            return Http::response(FinventiTestKit::payment(['id' => (int) basename($request->url()), 'status' => 'ACCEPTED']));
        },
    ]);
    foreach (['a', 'b', 'c'] as $key) {
        finventiSyncSend($this->user, $this->account, SepaScheme::Sct, "batch-{$key}");
    }

    $this->travel(3)->minutes();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();
    Http::assertNotSent(fn (Request $request): bool => $request->url() === FinventiTestKit::API . '/v3/payments/803');

    // The first two were checked a minute ago, so the next run takes the third.
    $this->travel(1)->minutes();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();
    Http::assertSent(fn (Request $request): bool => $request->url() === FinventiTestKit::API . '/v3/payments/803');
});

it('credits a received payment that never got a webhook once, and a second run books nothing', function (): void {
    $iban = app(IbanAllocator::class)->forAccount($this->account)->value();
    $details = FinventiTestKit::payment([
        'id'               => 950,
        'direction'        => 'INBOUND',
        'status'           => 'COMPLETED',
        'instructedAmount' => 1234,
        'endToEndId'       => 'THEIR-E2E-950',
        'purpose'          => 'Rent December',
        'createdAt'        => now()->subMinutes(5)->utc()->format('Y-m-d\TH:i:s\Z'),
        'debtor'           => ['name' => 'Jonas Jonaitis', 'account' => ['iban' => 'DE89370400440532013000'], 'agent' => ['bic' => 'COBADEFFXXX']],
        'creditor'         => ['name' => 'Ona Onaite', 'account' => ['iban' => $iban], 'agent' => ['bic' => 'FINALT21XXX']],
    ]);
    $this->inbound = [[
        'id'     => 950, 'type' => 'PAYMENT', 'direction' => 'INBOUND', 'scheme' => 'SEPA_CT', 'status' => 'COMPLETED',
        'amount' => 1234, 'currency' => 'EUR', 'endToEndId' => 'THEIR-E2E-950', 'createdAt' => $details['createdAt'],
        'debtor' => $details['debtor'], 'creditor' => $details['creditor'], 'metadata' => [],
    ]];
    Http::fake([
        FinventiTestKit::TOKEN_URL                => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/950' => Http::response($details),
    ]);

    $firstRun = now()->copy();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    $incoming = SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('message_id', FinventiIds::incomingMessageId(950))->first();
    expect($incoming?->status)->toBe(SepaPaymentStatus::Credited)
        ->and(finventiSyncBalance($this->account))->toBe(11234);

    $this->travel(1)->minutes();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    $listings = Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'direction=INBOUND'))->values();
    expect(finventiSyncBalance($this->account))->toBe(11234)
        ->and(LedgerPosting::query()->where('reference', 'like', 'sepa:in:' . FinventiIds::incomingMessageId(950) . ':%')->count())->toBe(1)
        ->and(Http::recorded(fn (Request $request): bool => $request->url() === FinventiTestKit::API . '/v3/payments/950'))->toHaveCount(1)
        ->and($listings)->toHaveCount(2);

    // Both runs ask for received payments and returns. The second run starts
    // from the first run's time less the overlap, so a payment Finventi
    // created just before the first run is still seen.
    $second = $listings[1][0];
    assert($second instanceof Request);
    expect($second->url())->toContain('types=PAYMENT&types=PAYMENT_RETURN')
        ->and($second->url())->toContain('datetimeFrom=' . rawurlencode($firstRun->copy()->subMinutes(30)->utc()->format('Y-m-d\TH:i:s\Z')));
});

it('records a new transaction with an insert that ignores a duplicate, without locking a missing row first', function (): void {
    DB::enableQueryLog();

    app(FinventiStatusSync::class)->apply(FinventiNotice::fromPayment(FinventiTestKit::payment(['id' => 4242, 'status' => 'ACCEPTED'])));

    $queries = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $sql): bool => str_contains($sql, 'sepa_finventi_transactions'))
        ->values();
    expect($queries->first())->toMatch('/^insert (or )?ignore |^insert .* on conflict do nothing$/i')
        ->and(SepaFinventiTransaction::query()->where('finventi_id', 4242)->value('status'))->toBe('ACCEPTED');
});

it('moves an existing transaction forward when the insert finds it already there', function (): void {
    SepaFinventiTransaction::query()->create([
        'finventi_id' => 4243, 'direction' => 'OUTBOUND', 'type' => 'PAYMENT', 'status' => 'SENT_TO_CLEAR', 'status_changed_at' => now(),
    ]);
    $sync = app(FinventiStatusSync::class);

    $sync->apply(FinventiNotice::fromPayment(FinventiTestKit::payment(['id' => 4243, 'status' => 'COMPLETED'])));
    $sync->apply(FinventiNotice::fromPayment(FinventiTestKit::payment(['id' => 4243, 'status' => 'ACCEPTED'])));

    expect(SepaFinventiTransaction::query()->where('finventi_id', 4243)->count())->toBe(1)
        ->and(SepaFinventiTransaction::query()->where('finventi_id', 4243)->value('status'))->toBe('COMPLETED');
});

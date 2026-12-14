<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Models\KycVerification;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Finventi\FinventiIds;
use App\Domain\Sepa\Finventi\Rails\DirectDebitCollection;
use App\Domain\Sepa\Finventi\Rails\FinventiDirectDebitCollections;
use App\Domain\Sepa\Finventi\Rails\FinventiSwiftPayments;
use App\Domain\Sepa\Finventi\Rails\SwiftTransfer;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FinventiTestKit;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    FinventiTestKit::enable();
    Http::preventStrayRequests();
    $this->travelTo(now()->setDate(2026, 12, 14)->setTime(8, 0));
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 100000);
    $this->iban = app(IbanAllocator::class)->forAccount($this->account)->value();
});

it('does nothing unless SEPA runs on Finventi', function (): void {
    config(['sepa.transport' => 'simulator']);
    Http::fake();

    $this->artisan('sepa:finventi-rails-sync')->assertSuccessful();

    Http::assertNothingSent();
});

it('finds a collection whose create answer was lost and links it', function (): void {
    config(['sepa.finventi.sdd.collections_enabled' => true]);
    Http::fake([
        FinventiTestKit::TOKEN_URL                       => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/createSepaDDPayment' => fn () => throw new ConnectionException('timed out'),
    ]);
    $payment = app(FinventiDirectDebitCollections::class)->collect($this->user, new DirectDebitCollection(
        accountUuid: $this->account->uuid,
        creditorId: 'LT30ZZZ123456789',
        debtorName: 'Jonas Jonaitis',
        debtorIban: 'DE89370400440532013000',
        amount: '10.00',
        mandateId: 'M-1',
        mandateSignedOn: '2026-01-01',
        sequenceType: 'RCUR',
        settlementDate: null,
        remittanceInfo: null,
        idempotencyKey: 'k-1',
    ));
    expect($payment->status)->toBe(SepaPaymentStatus::Submitted);

    $this->travel(5)->minutes();
    Http::fake([
        FinventiTestKit::API . '/v3/payments*' => Http::response(['data' => [FinventiTestKit::payment(['id' => 7100, 'scheme' => 'SEPA_DD', 'direction' => 'INBOUND', 'status' => 'COMPLETED', 'endToEndId' => $payment->end_to_end_id, 'instructedAmount' => 1000])]]),
    ]);

    $this->artisan('sepa:finventi-rails-sync')->assertSuccessful();

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Settled)
        ->and(Account::query()->where('uuid', $this->account->uuid)->firstOrFail()->getBalance('EUR'))->toBe(101000);
});

it('sends a SWIFT transfer Finventi does not know again with the same key', function (): void {
    config(['sepa.finventi.swift.enabled' => true, 'sepa.finventi.swift.settlement_iban' => 'LT111000011101001000']);
    KycVerification::create(['user_id' => $this->user->id, 'type' => KycVerification::TYPE_IDENTITY, 'status' => KycVerification::STATUS_COMPLETED, 'provider' => 'ondato', 'verification_data' => [], 'city' => 'Vilnius', 'country' => 'LT']);
    Http::fake([
        FinventiTestKit::TOKEN_URL                      => FinventiTestKit::token(),
        FinventiTestKit::API . '/v2/transactions/swift' => Http::sequence()->pushResponse(Http::response(['code' => 'INTERNAL'], 503))->push(['transactionId' => 9001, 'status' => 'Created']),
        FinventiTestKit::API . '/v3/payments*'          => Http::response(['data' => []]),
    ]);
    $payment = app(FinventiSwiftPayments::class)->send($this->user, new SwiftTransfer($this->account->uuid, 'EUR', '100.00', 'Recipient Ltd', 'GB82WEST12345698765432', null, 'GB', 'London', null, 'k-2'));
    expect($payment->status)->toBe(SepaPaymentStatus::Submitted);

    $this->travel(5)->minutes();
    $this->artisan('sepa:finventi-rails-sync')->assertSuccessful();

    $keys = collect(Http::recorded())
        ->filter(fn (array $pair): bool => str_ends_with($pair[0]->url(), '/v2/transactions/swift'))
        ->map(fn (array $pair): string => $pair[0]->header('Idempotency-Key')[0] ?? '')
        ->unique();
    expect($keys)->toHaveCount(1)
        ->and(SepaPayment::query()->count())->toBe(1);
});

it('reads collections against our customers whose webhook never arrived', function (): void {
    config(['sepa.finventi.sdd.debits_enabled' => true]);
    $item = FinventiTestKit::payment(['id' => 8001, 'scheme' => 'SEPA_DD', 'direction' => 'OUTBOUND', 'status' => 'COMPLETED', 'instructedAmount' => 2500, 'endToEndId' => 'UTIL-1',
        'debtor'                           => ['name' => 'Ona Onaite', 'account' => ['iban' => $this->iban]], 'creditor' => ['name' => 'Power Company', 'account' => ['iban' => 'DE89370400440532013000']]]);
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/8001' => Http::response($item),
        FinventiTestKit::API . '/v3/payments?*'    => Http::response(['data' => [$item], 'meta' => []]),
    ]);

    $this->artisan('sepa:finventi-rails-sync')->assertSuccessful();
    $this->artisan('sepa:finventi-rails-sync')->assertSuccessful();

    expect(SepaPayment::query()->where('message_id', FinventiIds::railMessageId('FNVD', 8001))->value('status'))->toBe(SepaPaymentStatus::Settled)
        ->and(Account::query()->where('uuid', $this->account->uuid)->firstOrFail()->getBalance('EUR'))->toBe(97500);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'scheme=SEPA_DD') && str_contains($request->url(), 'direction=OUTBOUND'));
});

it('never sends a pending SWIFT transfer that was not debited, and rejects it', function (): void {
    config(['sepa.finventi.swift.enabled' => true, 'sepa.finventi.swift.settlement_iban' => 'LT111000011101001000']);
    $payment = SepaPayment::open([
        'uuid'            => (string) Illuminate\Support\Str::uuid(),
        'direction'       => App\Domain\Sepa\Enums\SepaDirection::Outgoing,
        'scheme'          => App\Domain\Sepa\Enums\SepaScheme::Swift,
        'status'          => SepaPaymentStatus::Pending,
        'account_uuid'    => $this->account->uuid,
        'user_id'         => $this->user->id,
        'amount_cents'    => 10000,
        'currency'        => 'EUR',
        'debtor_name'     => 'Ona Onaite',
        'debtor_iban'     => $this->iban,
        'creditor_name'   => 'Recipient Ltd',
        'creditor_iban'   => 'GB82WEST12345698765432',
        'creditor_bic'    => null,
        'remittance_info' => null,
        'end_to_end_id'   => 'E2ECRASHED',
        'message_id'      => 'FAWcrashed',
        'uetr'            => (string) Illuminate\Support\Str::uuid(),
        'idempotency_key' => 'k-crash',
        'metadata'        => ['swift' => ['account_kind' => 'iban', 'creditor_country' => 'GB', 'creditor_town' => 'London', 'debtor_country' => 'LT', 'debtor_town' => 'Vilnius', 'charge_bearer' => 'SHAR']],
    ]);
    $this->travel(30)->minutes();
    Http::fake([
        FinventiTestKit::TOKEN_URL                      => FinventiTestKit::token(),
        FinventiTestKit::API . '/v2/transactions/swift' => Http::response(['transactionId' => 9001, 'status' => 'Created']),
        FinventiTestKit::API . '/v3/payments*'          => Http::response(['data' => []]),
    ]);

    $this->artisan('sepa:finventi-rails-sync')->assertSuccessful();

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/v2/transactions/swift'));
    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Rejected)
        ->and(Account::query()->where('uuid', $this->account->uuid)->firstOrFail()->getBalance('EUR'))->toBe(100000);
});

it('keeps a SWIFT transfer with an unclear first answer unresolved when the resend has no token', function (): void {
    config(['sepa.finventi.swift.enabled' => true, 'sepa.finventi.swift.settlement_iban' => 'LT111000011101001000']);
    KycVerification::create(['user_id' => $this->user->id, 'type' => KycVerification::TYPE_IDENTITY, 'status' => KycVerification::STATUS_COMPLETED, 'provider' => 'ondato', 'verification_data' => [], 'city' => 'Vilnius', 'country' => 'LT']);
    $creates = 0;
    // One fake for the whole test: the first create times out, the resend
    // gets 401 and the new token request fails.
    Http::fake([
        FinventiTestKit::TOKEN_URL                      => Http::sequence()->pushResponse(FinventiTestKit::token())->whenEmpty(Http::response(['error' => 'unavailable'], 500)),
        FinventiTestKit::API . '/v2/transactions/swift' => function () use (&$creates) {
            $creates++;
            if ($creates === 1) {
                throw new ConnectionException('timed out');
            }

            return Http::response([], 401);
        },
        FinventiTestKit::API . '/v3/payments*' => Http::response(['data' => []]),
    ]);
    $payment = app(FinventiSwiftPayments::class)->send($this->user, new SwiftTransfer($this->account->uuid, 'EUR', '100.00', 'Recipient Ltd', 'GB82WEST12345698765432', null, 'GB', 'London', null, 'k-3'));
    expect($payment->status)->toBe(SepaPaymentStatus::Submitted);

    $this->travel(5)->minutes();
    $this->artisan('sepa:finventi-rails-sync')->assertSuccessful();

    expect($creates)->toBe(2)
        ->and($payment->refresh()->status)->toBe(SepaPaymentStatus::Submitted)
        ->and(Account::query()->where('uuid', $this->account->uuid)->firstOrFail()->getBalance('EUR'))->toBe(90000);
});

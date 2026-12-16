<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Banking\Services\IntelligentRoutingService;
use App\Domain\PaymentRails\Models\PaymentRailTransaction;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Models\SepaPayment;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
    Sanctum::actingAs($this->user, ['read', 'write', 'delete']);
});

function sepaRailBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function sepaRailBody(string $accountUuid, array $overrides = []): array
{
    return array_merge([
        'amount'       => '25.00',
        'currency'     => 'EUR',
        'country'      => 'DE',
        'account_uuid' => $accountUuid,
        'beneficiary'  => ['name' => 'Hans Muster', 'iban' => 'DE89370400440532013000'],
    ], $overrides);
}

it('sends a normal SEPA payment through the connector', function (): void {
    $response = $this->postJson('/api/v1/payment-rails/send', sepaRailBody($this->account->uuid), ['Idempotency-Key' => 'rail-key-000000001'])
        ->assertCreated();

    $payment = SepaPayment::query()->sole();
    expect($response->json('data.transaction_id'))->toBe($payment->uuid)
        ->and($response->json('data.status'))->toBe($payment->status->value)
        ->and($payment->creditor_name)->toBe('Hans Muster')
        ->and(sepaRailBalance($this->account))->toBe(7500)
        ->and(PaymentRailTransaction::query()->count())->toBe(0);
});

it('sends an instant SEPA payment that settles at once', function (): void {
    $response = $this->postJson('/api/v1/payment-rails/send', sepaRailBody($this->account->uuid, ['urgency' => 'instant']), ['Idempotency-Key' => 'rail-key-000000002'])
        ->assertCreated()
        ->assertJsonPath('data.rail', 'SEPA_INSTANT')
        ->assertJsonPath('data.status', 'settled');

    expect(SepaPayment::query()->sole()->scheme)->toBe(SepaScheme::SctInst)
        ->and($response->json('data.transaction_id'))->toBe(SepaPayment::query()->sole()->uuid);
});

it('refuses a SEPA payment without an Idempotency-Key', function (): void {
    $this->postJson('/api/v1/payment-rails/send', sepaRailBody($this->account->uuid))
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'ERR_SEPA_012');

    expect(SepaPayment::query()->count())->toBe(0);
});

it('keeps the old record while SEPA is off', function (): void {
    config(['sepa.enabled' => false]);

    $this->postJson('/api/v1/payment-rails/send', sepaRailBody($this->account->uuid))->assertCreated();

    expect(PaymentRailTransaction::query()->count())->toBe(1)
        ->and(SepaPayment::query()->count())->toBe(0);
});

it('shows the SEPA payment to its owner only', function (): void {
    $uuid = $this->postJson('/api/v1/payment-rails/send', sepaRailBody($this->account->uuid, ['urgency' => 'instant']), ['Idempotency-Key' => 'rail-key-000000003'])
        ->json('data.transaction_id');

    $this->getJson("/api/v1/payment-rails/transactions/{$uuid}")
        ->assertOk()
        ->assertJsonPath('data.transaction_id', $uuid)
        ->assertJsonPath('data.rail', 'sepa_instant')
        ->assertJsonPath('data.amount', '25.00')
        ->assertJsonPath('data.status', 'settled')
        ->assertJsonPath('data.direction', 'debit')
        ->assertJsonPath('data.external_id', SepaPayment::query()->sole()->end_to_end_id);

    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);
    $this->getJson("/api/v1/payment-rails/transactions/{$uuid}")->assertNotFound();
});

it('sends a SEPA payment through GraphQL', function (): void {
    $response = $this->postJson('/graphql', [
        'query'     => 'mutation($account: ID, $key: String) { paymentRailsSend(amount: "25.00", currency: "EUR", country: "DE", urgency: "instant", accountUuid: $account, idempotencyKey: $key, beneficiary: {name: "Hans Muster", iban: "DE89370400440532013000"}) { transaction_id rail status } }',
        'variables' => ['account' => $this->account->uuid, 'key' => 'rail-gql-key-0000001'],
    ])->assertOk();

    expect($response->json('errors'))->toBeNull()
        ->and($response->json('data.paymentRailsSend.transaction_id'))->toBe(SepaPayment::query()->sole()->uuid)
        ->and($response->json('data.paymentRailsSend.status'))->toBe('settled');
});

it('routes a large instant payment by our own cap only', function (): void {
    config(['sepa.instant.max_amount' => '']);
    expect(app(IntelligentRoutingService::class)->selectOptimalRail('150000.00', 'EUR', 'DE', 'instant')['recommended_rail'])->toBe('SEPA_INSTANT');

    config(['sepa.instant.max_amount' => '100000.00']);
    expect(app(IntelligentRoutingService::class)->selectOptimalRail('150000.00', 'EUR', 'DE', 'instant')['recommended_rail'])->toBe('SEPA');
});

it('checks the payee name and BIC like the SEPA route', function (array $beneficiary): void {
    $this->postJson('/api/v1/payment-rails/send', sepaRailBody($this->account->uuid, ['beneficiary' => $beneficiary]), ['Idempotency-Key' => 'rail-key-000000009'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'ERR_SEPA_013');

    expect(SepaPayment::query()->count())->toBe(0)
        ->and(sepaRailBalance($this->account))->toBe(10000);
})->with([
    'long name' => [['name' => str_repeat('A', 71), 'iban' => 'DE89370400440532013000']],
    'bad BIC'   => [['name' => 'Hans Muster', 'iban' => 'DE89370400440532013000', 'bic' => 'NOT-A-BIC']],
]);

it('limits how often the send route can be called', function (): void {
    $middleware = Illuminate\Support\Facades\Route::getRoutes()->getByName('api.payment-rails.send')?->gatherMiddleware() ?? [];

    expect($middleware)->toContain('api.rate_limit:mutation');
});

it('never routes to SEPA Instant while the own cap is not an amount, as the payment service refuses it then', function (string $cap): void {
    config(['sepa.instant.max_amount' => $cap]);

    expect(app(IntelligentRoutingService::class)->selectOptimalRail('25.00', 'EUR', 'DE', 'instant')['recommended_rail'])->toBe('SEPA');
})->with(['an exponent' => '1e5', 'a space' => '15 000', 'a negative amount' => '-5', 'three decimals' => '100.001', 'zero' => '0.00']);

it('routes to SEPA Instant up to the own cap and no further', function (): void {
    config(['sepa.instant.max_amount' => '100.00']);
    $routing = app(IntelligentRoutingService::class);

    expect($routing->selectOptimalRail('100.00', 'EUR', 'DE', 'instant')['recommended_rail'])->toBe('SEPA_INSTANT')
        ->and($routing->selectOptimalRail('100.01', 'EUR', 'DE', 'instant')['recommended_rail'])->toBe('SEPA');
});

it('refuses an instant payment through the rail router while the own cap is not an amount', function (): void {
    config(['sepa.instant.max_amount' => '1e5']);

    $this->postJson('/api/v1/payment-rails/send', sepaRailBody($this->account->uuid, ['urgency' => 'instant']), ['Idempotency-Key' => 'rail-key-000000031'])
        ->assertCreated()
        ->assertJsonPath('data.rail', 'SEPA');

    expect(SepaPayment::query()->sole()->scheme)->toBe(SepaScheme::Sct);
});

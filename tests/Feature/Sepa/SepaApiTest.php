<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $this->user = User::factory()->create();
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
    Sanctum::actingAs($this->user, ['read', 'write', 'delete']);
});

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function sepaApiBody(string $accountUuid, array $overrides = []): array
{
    return array_merge([
        'account_uuid'    => $accountUuid,
        'creditor_name'   => 'Hans Muster',
        'creditor_iban'   => 'DE89370400440532013000',
        'amount'          => '12.50',
        'remittance_info' => 'Invoice 7',
    ], $overrides);
}

function sepaBalanceOf(string $uuid): int
{
    return Account::query()->where('uuid', $uuid)->firstOrFail()->getBalance('EUR');
}

it('answers 404 on every route while SEPA is off', function (): void {
    config(['sepa.enabled' => false]);

    $this->getJson("/api/v1/sepa/account?account_uuid={$this->account->uuid}")->assertNotFound();
    $this->getJson('/api/v1/sepa/payments')->assertNotFound();
    $this->postJson('/api/v1/sepa/payments', sepaApiBody($this->account->uuid), ['Idempotency-Key' => 'sepa-test-key-0001'])->assertNotFound();
});

it('shows the account IBAN and BIC', function (): void {
    $this->getJson("/api/v1/sepa/account?account_uuid={$this->account->uuid}")
        ->assertOk()
        ->assertJsonPath('data.bic', 'FINALT21XXX')
        ->assertJsonPath('data.account_uuid', $this->account->uuid)
        ->assertJson(fn ($json) => $json->where('data.iban', fn (string $iban): bool => str_starts_with($iban, 'LT') && substr($iban, 4, 5) === '12345')->etc());
});

it('sends a payment', function (): void {
    $response = $this->postJson('/api/v1/sepa/payments', sepaApiBody($this->account->uuid), ['Idempotency-Key' => 'sepa-test-key-0001'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'submitted')
        ->assertJsonPath('data.amount', '12.50')
        ->assertJsonPath('data.currency', 'EUR')
        ->assertJsonPath('data.direction', 'outgoing')
        ->assertJsonMissingPath('data.metadata');

    expect(sepaBalanceOf($this->account->uuid))->toBe(8750);

    $id = $response->json('data.id');
    $this->getJson("/api/v1/sepa/payments/{$id}")->assertOk()->assertJsonPath('data.id', $id);
    $this->getJson('/api/v1/sepa/payments')->assertOk()->assertJsonPath('data.0.id', $id);
});

it('refuses bad amounts', function (string $amount): void {
    $this->postJson('/api/v1/sepa/payments', sepaApiBody($this->account->uuid, ['amount' => $amount]), ['Idempotency-Key' => 'sepa-test-key-' . md5($amount)])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'ERR_SEPA_002');
})->with(['0', '-1', '1.005']);

it('accepts one decimal as cents', function (): void {
    $this->postJson('/api/v1/sepa/payments', sepaApiBody($this->account->uuid, ['amount' => '10.1']), ['Idempotency-Key' => 'sepa-test-key-0002'])
        ->assertCreated()
        ->assertJsonPath('data.amount', '10.10');
});

it('refuses a bad IBAN', function (): void {
    $this->postJson('/api/v1/sepa/payments', sepaApiBody($this->account->uuid, ['creditor_iban' => 'DE00370400440532013000']), ['Idempotency-Key' => 'sepa-test-key-0003'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'ERR_SEPA_001');
});

it('answers 404 for another user\'s account, with no debit', function (): void {
    $other = Account::factory()->create();
    LedgerBalances::seed($other->uuid, 'EUR', 10000);

    $this->postJson('/api/v1/sepa/payments', sepaApiBody($other->uuid), ['Idempotency-Key' => 'sepa-test-key-0004'])->assertNotFound();
    $this->getJson("/api/v1/sepa/account?account_uuid={$other->uuid}")->assertNotFound();

    expect(sepaBalanceOf($other->uuid))->toBe(10000);
});

it('answers 404 for another user\'s payment', function (): void {
    $id = $this->postJson('/api/v1/sepa/payments', sepaApiBody($this->account->uuid), ['Idempotency-Key' => 'sepa-test-key-0005'])->json('data.id');

    $stranger = User::factory()->create();
    Sanctum::actingAs($stranger, ['read', 'write', 'delete']);

    $this->getJson("/api/v1/sepa/payments/{$id}")->assertNotFound()->assertJsonPath('error.code', 'ERR_SEPA_005');
    $this->getJson('/api/v1/sepa/payments')->assertOk()->assertJsonCount(0, 'data');
});

it('requires an idempotency key', function (): void {
    $this->postJson('/api/v1/sepa/payments', sepaApiBody($this->account->uuid))->assertStatus(422)->assertJsonPath('error.code', 'ERR_VALIDATION_001');
});

it('answers 404, not 500, in production while SEPA is off', function (): void {
    config(['sepa.enabled' => false, 'sepa.transport' => 'simulator']);
    $this->app['env'] = 'production';

    try {
        expect(app(App\Http\Controllers\Api\Sepa\SepaPaymentController::class))->toBeObject();
        $this->getJson('/api/v1/sepa/payments')->assertNotFound();
    } finally {
        $this->app['env'] = 'testing';
    }
});

it('sends an instant payment that settles at once', function (): void {
    $this->postJson('/api/v1/sepa/payments', sepaApiBody($this->account->uuid, ['scheme' => 'sct_inst']), ['Idempotency-Key' => 'sepa-test-key-inst1'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'settled')
        ->assertJsonPath('data.scheme', 'sct_inst');

    expect(sepaBalanceOf($this->account->uuid))->toBe(8750);
});

it('refuses an unknown scheme', function (): void {
    $this->postJson('/api/v1/sepa/payments', sepaApiBody($this->account->uuid, ['scheme' => 'foo']), ['Idempotency-Key' => 'sepa-test-key-foo01'])
        ->assertStatus(422);

    expect(sepaBalanceOf($this->account->uuid))->toBe(10000);
});

it('refuses an instant payment above the own limit with ERR_SEPA_008', function (): void {
    config(['sepa.instant.max_amount' => '10.00']);

    $this->postJson('/api/v1/sepa/payments', sepaApiBody($this->account->uuid, ['scheme' => 'sct_inst']), ['Idempotency-Key' => 'sepa-test-key-cap01'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'ERR_SEPA_008');
});

it('lists returned and unknown payments with their reason', function (): void {
    $this->postJson('/api/v1/sepa/payments', sepaApiBody($this->account->uuid, ['creditor_name' => 'RETURN AC04']), ['Idempotency-Key' => 'sepa-test-key-ret01'])->assertCreated();
    $this->postJson('/api/v1/sepa/payments', sepaApiBody($this->account->uuid, ['creditor_name' => 'TIMEOUT', 'scheme' => 'sct_inst']), ['Idempotency-Key' => 'sepa-test-key-tmo01'])->assertCreated();
    app(App\Domain\Sepa\Transport\SimulatorTransport::class)->runCycle();
    app(App\Domain\Sepa\Transport\SimulatorTransport::class)->runCycle();
    $timeout = App\Domain\Sepa\Models\SepaPayment::query()->where('creditor_name', 'TIMEOUT')->firstOrFail();
    $timeout->moveTo(App\Domain\Sepa\Enums\SepaPaymentStatus::Unknown);

    $rows = collect($this->getJson('/api/v1/sepa/payments')->assertOk()->json('data'))->keyBy('creditor_name');

    expect($rows['RETURN AC04']['status'])->toBe('returned')
        ->and($rows['RETURN AC04']['reason_code'])->toBe('AC04')
        ->and($rows['TIMEOUT']['status'])->toBe('unknown');
});

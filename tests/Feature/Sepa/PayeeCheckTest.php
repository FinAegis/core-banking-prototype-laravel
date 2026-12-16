<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Contracts\PayeeVerifier;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Payee\PayeeCheck;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $this->user = User::factory()->create(['name' => 'Jonas Jonaitis']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);

    $this->holder = User::factory()->create(['name' => 'Ona Onaitė']);
    $this->holderAccount = Account::factory()->create(['user_uuid' => $this->holder->uuid]);
    $this->holderIban = app(IbanAllocator::class)->forAccount($this->holderAccount)->value();

    Sanctum::actingAs($this->user, ['read', 'write', 'delete']);
});

function sepaPayeeBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function sepaPayeeBody(string $accountUuid, array $overrides = []): array
{
    return array_merge([
        'account_uuid'  => $accountUuid,
        'creditor_name' => 'VOP NO MATCH',
        'creditor_iban' => 'DE89370400440532013000',
        'amount'        => '12.50',
    ], $overrides);
}

it('answers a name check for one of our IBANs', function (): void {
    $this->postJson('/api/v1/sepa/payee-checks', ['iban' => $this->holderIban, 'name' => 'Ona Onaite'])
        ->assertOk()
        ->assertJsonPath('data.result', 'match')
        ->assertJsonPath('data.suggested_name', null);
});

it('returns only the holder name for a close match', function (): void {
    $response = $this->postJson('/api/v1/sepa/payee-checks', ['iban' => $this->holderIban, 'name' => 'Ona Onaitte'])
        ->assertOk()
        ->assertJsonPath('data.result', 'close_match')
        ->assertJsonPath('data.suggested_name', 'Ona Onaitė');

    expect(array_keys($response->json()))->toBe(['success', 'data'])
        ->and(array_keys($response->json('data')))->toBe(['result', 'suggested_name']);
});

it('answers not possible for an IBAN of ours that was never given out', function (): void {
    $unknown = Iban::lithuanian('12345', '99999999999')->value();

    $this->postJson('/api/v1/sepa/payee-checks', ['iban' => $unknown, 'name' => 'Ona Onaite'])
        ->assertOk()
        ->assertJsonPath('data.result', 'not_possible')
        ->assertJsonPath('data.suggested_name', null);
});

it('refuses an IBAN that is not valid', function (): void {
    $this->postJson('/api/v1/sepa/payee-checks', ['iban' => 'DE00370400440532013000', 'name' => 'Hans Muster'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'ERR_SEPA_001');
});

it('allows 30 checks a minute per user', function (): void {
    for ($i = 0; $i < 30; $i++) {
        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => 'DE89370400440532013000', 'name' => 'Hans Muster'])->assertOk();
    }

    $this->postJson('/api/v1/sepa/payee-checks', ['iban' => 'DE89370400440532013000', 'name' => 'Hans Muster'])->assertStatus(429);
});

it('refuses a payment to a name that does not match until the customer confirms it', function (): void {
    $this->postJson('/api/v1/sepa/payments', sepaPayeeBody($this->account->uuid), ['Idempotency-Key' => 'sepa-payee-key-0001'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'ERR_SEPA_009')
        ->assertJsonPath('error.payee_check.result', 'no_match')
        ->assertJsonPath('error.payee_check.suggested_name', null);

    expect(SepaPayment::query()->count())->toBe(0)
        ->and(sepaPayeeBalance($this->account))->toBe(10000);

    $created = $this->postJson('/api/v1/sepa/payments', sepaPayeeBody($this->account->uuid, ['payee_check_accepted' => true]), ['Idempotency-Key' => 'sepa-payee-key-0002'])
        ->assertCreated();

    $payment = SepaPayment::query()->where('uuid', $created->json('data.uuid') ?? $created->json('data.id'))->first() ?? SepaPayment::query()->sole();
    expect($payment->metadata['payee_check']['accepted'] ?? null)->toBeTrue()
        ->and($payment->metadata['payee_check']['result'] ?? null)->toBe('no_match')
        ->and($payment->metadata['payee_check']['checked_at'] ?? null)->toBeString()
        ->and(sepaPayeeBalance($this->account))->toBe(8750);

    // A replay of the same key returns the same payment without a new check.
    /** @var ArrayObject<int, string> $calls */
    $calls = new ArrayObject();
    app()->instance(PayeeVerifier::class, new class ($calls) implements PayeeVerifier {
        /** @param ArrayObject<int, string> $calls */
        public function __construct(private ArrayObject $calls)
        {
        }

        public function verify(Iban $iban, string $name): PayeeCheck
        {
            $this->calls->append($name);

            throw new RuntimeException('no check expected');
        }
    });
    $this->postJson('/api/v1/sepa/payments', sepaPayeeBody($this->account->uuid, ['payee_check_accepted' => true]), ['Idempotency-Key' => 'sepa-payee-key-0002'])
        ->assertSuccessful();
    expect(SepaPayment::query()->count())->toBe(1)
        ->and($calls->count())->toBe(0);
});

it('needs the confirmation when the name cannot be checked', function (): void {
    $this->postJson('/api/v1/sepa/payments', sepaPayeeBody($this->account->uuid, ['creditor_name' => 'VOP UNAVAILABLE']), ['Idempotency-Key' => 'sepa-payee-key-0003'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'ERR_SEPA_009')
        ->assertJsonPath('error.payee_check.result', 'not_possible');
});

it('suggests the holder name for a close match before sending', function (): void {
    $this->postJson('/api/v1/sepa/payments', sepaPayeeBody($this->account->uuid, ['creditor_name' => 'VOP CLOSE Hans']), ['Idempotency-Key' => 'sepa-payee-key-0004'])
        ->assertStatus(422)
        ->assertJsonPath('error.payee_check.result', 'close_match')
        ->assertJsonPath('error.payee_check.suggested_name', 'Hans Muster');
});

it('answers 409 when the confirmed payment reuses the key of the refusal', function (): void {
    // The API reference tells clients to send the confirmed payment with a
    // new Idempotency-Key, because the first key keeps the refusal.
    $this->postJson('/api/v1/sepa/payments', sepaPayeeBody($this->account->uuid), ['Idempotency-Key' => 'sepa-payee-key-0005'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'ERR_SEPA_009');

    $this->postJson('/api/v1/sepa/payments', sepaPayeeBody($this->account->uuid, ['payee_check_accepted' => true]), ['Idempotency-Key' => 'sepa-payee-key-0005'])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'ERR_IDEMPOTENCY_409');

    expect(SepaPayment::query()->count())->toBe(0)
        ->and(sepaPayeeBalance($this->account))->toBe(10000);
});

it('keeps the name check limit apart from the other limits of the same user', function (): void {
    // A plain throttle elsewhere in the app counts each user under one key.
    for ($i = 0; $i < 30; $i++) {
        RateLimiter::hit(sha1((string) $this->user->getAuthIdentifier()), 60);
    }

    $this->postJson('/api/v1/sepa/payee-checks', ['iban' => 'DE89370400440532013000', 'name' => 'Hans Muster'])->assertOk();
});

it('counts the name checks of each user apart, and the API and the wallet page together', function (): void {
    for ($i = 0; $i < 30; $i++) {
        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => 'DE89370400440532013000', 'name' => 'Hans Muster'])->assertOk();
    }

    $this->actingAs($this->user)->post('/wallet/sepa/check', [
        'creditor_name' => 'Hans Muster', 'creditor_iban' => 'DE89370400440532013000', 'creditor_bic' => '', 'amount' => '12.50', 'remittance_info' => '', 'scheme' => 'sct', 'idempotency_key' => 'k',
    ])->assertStatus(429);

    Sanctum::actingAs($this->holder, ['read', 'write', 'delete']);
    $this->postJson('/api/v1/sepa/payee-checks', ['iban' => 'DE89370400440532013000', 'name' => 'Hans Muster'])->assertOk();
});

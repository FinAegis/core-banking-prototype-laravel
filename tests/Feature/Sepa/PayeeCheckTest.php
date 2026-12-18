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
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $this->user = User::factory()->create(['name' => 'Jonas Jonaitis']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);

    $this->holder = User::factory()->create(['name' => 'Ona Onaitė']);
    sepaPayeeVerified($this->holder, 'Ona', 'Onaitė');
    $this->holderAccount = Account::factory()->create(['user_uuid' => $this->holder->uuid]);
    $this->holderIban = app(IbanAllocator::class)->forAccount($this->holderAccount)->value();

    Sanctum::actingAs($this->user, ['read', 'write', 'delete']);
});

/** A completed identity check: the payee name check shows this name. */
function sepaPayeeVerified(User $user, string $first, string $last): void
{
    App\Domain\Compliance\Models\KycVerification::create([
        'user_id'            => $user->id,
        'type'               => App\Domain\Compliance\Models\KycVerification::TYPE_IDENTITY,
        'status'             => App\Domain\Compliance\Models\KycVerification::STATUS_COMPLETED,
        'provider'           => 'ondato',
        'provider_reference' => 'idv-' . Str::random(10),
        'target_level'       => 'verified',
        'verification_data'  => [],
        'first_name'         => $first,
        'last_name'          => $last,
        'completed_at'       => now(),
    ]);
}

/**
 * The $n-th German IBAN, so that limit tests do not check one IBAN more
 * often than PayeeCheckGate::CHECKS_PER_IBAN allows.
 */
function sepaPayeeDeIban(int $n): string
{
    $bban = '37040044' . str_pad((string) $n, 10, '0', STR_PAD_LEFT);
    $check = 98 - (int) bcmod($bban . '131400', '97');

    return 'DE' . str_pad((string) $check, 2, '0', STR_PAD_LEFT) . $bban;
}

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

it('allows 10 checks a minute per user', function (): void {
    for ($i = 0; $i < 10; $i++) {
        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => sepaPayeeDeIban($i), 'name' => 'Hans Muster'])->assertOk();
    }

    $this->postJson('/api/v1/sepa/payee-checks', ['iban' => sepaPayeeDeIban(99), 'name' => 'Hans Muster'])->assertStatus(429);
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
    for ($i = 0; $i < 10; $i++) {
        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => sepaPayeeDeIban($i), 'name' => 'Hans Muster'])->assertOk();
    }

    $this->actingAs($this->user)->post('/wallet/sepa/check', [
        'creditor_name' => 'Hans Muster', 'creditor_iban' => 'DE89370400440532013000', 'creditor_bic' => '', 'amount' => '12.50', 'remittance_info' => '', 'scheme' => 'sct', 'idempotency_key' => (string) Str::uuid(),
    ])->assertStatus(429);

    Sanctum::actingAs($this->holder, ['read', 'write', 'delete']);
    $this->postJson('/api/v1/sepa/payee-checks', ['iban' => 'DE89370400440532013000', 'name' => 'Hans Muster'])->assertOk();
});

/**
 * Counts the name checks that reach the provider, and answers like the
 * built-in check.
 */
function payeeCountingVerifier(): object
{
    $counter = new class (app(PayeeVerifier::class)) implements PayeeVerifier {
        public int $calls = 0;

        public function __construct(private readonly PayeeVerifier $inner)
        {
        }

        public function verify(Iban $iban, string $name): PayeeCheck
        {
            $this->calls++;

            return $this->inner->verify($iban, $name);
        }
    };
    app()->instance(PayeeVerifier::class, $counter);

    return $counter;
}

it('stops reading payee names through refused payments once the name check limit is reached', function (): void {
    $verifier = payeeCountingVerifier();

    // A refused payment tells the name the account is held in.
    for ($i = 0; $i < 10; $i++) {
        $this->postJson('/api/v1/sepa/payments', sepaPayeeBody($this->account->uuid, ['creditor_name' => 'VOP CLOSE MATCH', 'creditor_iban' => sepaPayeeDeIban($i)]), ['Idempotency-Key' => sprintf('sepa-payee-limit-%04d', $i)])
            ->assertStatus(422)
            ->assertJsonPath('error.payee_check.suggested_name', 'Hans Muster');
    }

    // Past the limit the payment is not stopped, but it shows no name:
    // the payer may still confirm "not possible".
    $this->postJson('/api/v1/sepa/payments', sepaPayeeBody($this->account->uuid, ['creditor_name' => 'VOP CLOSE MATCH', 'creditor_iban' => sepaPayeeDeIban(10)]), ['Idempotency-Key' => 'sepa-payee-limit-0010'])
        ->assertStatus(422)
        ->assertJsonPath('error.payee_check.result', 'not_possible')
        ->assertJsonPath('error.payee_check.suggested_name', null);

    expect($verifier->calls)->toBe(10)
        ->and(SepaPayment::query()->count())->toBe(0);

    Sanctum::actingAs($this->holder, ['read', 'write', 'delete']);
    $this->postJson('/api/v1/sepa/payee-checks', ['iban' => 'DE89370400440532013000', 'name' => 'Hans Muster'])->assertOk();
});

it('counts the name checks of the API, the wallet page, payment rails and GraphQL against one limit', function (): void {
    $verifier = payeeCountingVerifier();

    for ($i = 0; $i < 3; $i++) {
        $this->postJson('/api/v1/sepa/payee-checks', ['iban' => sepaPayeeDeIban($i), 'name' => 'Hans Muster'])->assertOk();
        $this->postJson('/api/v1/payment-rails/send', [
            'amount'      => '12.50', 'currency' => 'EUR', 'country' => 'DE', 'account_uuid' => $this->account->uuid,
            'beneficiary' => ['name' => 'VOP NO MATCH', 'iban' => sepaPayeeDeIban(100 + $i)],
        ], ['Idempotency-Key' => sprintf('rail-payee-limit-%04d', $i)])->assertStatus(422);
    }
    for ($i = 0; $i < 4; $i++) {
        $this->actingAs($this->user)->post('/wallet/sepa/check', [
            'creditor_name' => 'Hans Muster', 'creditor_iban' => sepaPayeeDeIban(200 + $i), 'creditor_bic' => '', 'amount' => '12.50', 'remittance_info' => '', 'scheme' => 'sct', 'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect()->assertSessionHasNoErrors();
    }
    expect($verifier->calls)->toBe(10);

    // A check of its own is refused with 429. A payment is not stopped by
    // the limit: its check answers "not possible" without asking anyone, so
    // it waits for the payer's confirmation and shows no name.
    $this->postJson('/api/v1/sepa/payee-checks', ['iban' => sepaPayeeDeIban(300), 'name' => 'Hans Muster'])->assertStatus(429);
    $this->postJson('/api/v1/payment-rails/send', [
        'amount'      => '12.50', 'currency' => 'EUR', 'country' => 'DE', 'account_uuid' => $this->account->uuid,
        'beneficiary' => ['name' => 'VOP CLOSE MATCH', 'iban' => sepaPayeeDeIban(301)],
    ], ['Idempotency-Key' => 'rail-payee-limit-9999'])
        ->assertStatus(422)
        ->assertDontSee('Hans Muster');
    $graphql = $this->postJson('/graphql', [
        'query'     => 'mutation($account: ID, $key: String, $iban: String!) { paymentRailsSend(amount: "12.50", currency: "EUR", country: "DE", accountUuid: $account, idempotencyKey: $key, beneficiary: {name: "VOP CLOSE MATCH", iban: $iban}) { transaction_id } }',
        'variables' => ['account' => $this->account->uuid, 'key' => 'gql-payee-limit-0001', 'iban' => sepaPayeeDeIban(302)],
    ]);
    expect($graphql->json('errors.0.extensions.code'))->not->toBe('RATE_LIMITED')
        ->and((string) json_encode($graphql->json()))->not->toContain('Hans Muster');
    $this->actingAs($this->user)->post('/wallet/sepa/send', [
        'creditor_name' => 'VOP CLOSE MATCH', 'creditor_iban' => sepaPayeeDeIban(303), 'creditor_bic' => '', 'amount' => '12.50', 'remittance_info' => '', 'scheme' => 'sct', 'idempotency_key' => (string) Str::uuid(),
    ])->assertRedirect();

    expect($verifier->calls)->toBe(10)
        ->and(SepaPayment::query()->count())->toBe(0);
});

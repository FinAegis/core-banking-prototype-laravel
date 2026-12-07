<?php

declare(strict_types=1);

use App\Domain\Subscription\Iap\GooglePlayApi;
use App\Domain\Subscription\Iap\IapVerificationException;
use App\Domain\Subscription\Models\IapReceipt;
use App\Domain\Subscription\Models\IapSubscription;
use App\Domain\Subscription\Models\RevenueOutboxEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/*
 * POST /api/v1/subscription/iap/verify as the app really sends it
 * (finaegis-mobile src/services/api/subscription.ts): the client turns body
 * keys into snake_case, sends no productId, keys the request with
 * Idempotency-Key iap-verify:<original_transaction_id>, and finishes the
 * store transaction only on a 2xx. The answer is {data: record}.
 */

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    config([
        'subscription.iap.apple.bundle_id'             => 'app.zelta',
        'subscription.iap.google.package_name'         => 'app.zelta',
        'subscription.iap.google.webhook_audience'     => '',
        'subscription.iap.google.service_account_path' => null,
        'subscription.iap.google.service_account_json' => null,
        'subscription.iap.receipt_pepper'              => 'test-pepper',
    ]);
});

/**
 * @param array<string, mixed> $overrides
 */
function planJws(array $overrides = []): string
{
    $payload = array_merge([
        'bundleId'              => 'app.zelta',
        'originalTransactionId' => 'orig-plan-001',
        'transactionId'         => 'tx-plan-001',
        'productId'             => 'zelta_pro_monthly',
        'currency'              => 'USD',
        'price'                 => 799,
        'purchaseDate'          => now()->subMinute()->getTimestampMs(),
        'expiresDate'           => now()->addMonth()->getTimestampMs(),
        'inAppOwnershipType'    => 'PURCHASED',
        'environment'           => 'Sandbox',
    ], $overrides);

    $enc = static fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');

    return $enc((string) json_encode(['alg' => 'ES256'])) . '.' . $enc((string) json_encode($payload)) . '.' . $enc('sig');
}

/**
 * A Play Developer API purchases.subscriptionsv2 answer.
 *
 * @param array<string, mixed> $extra
 *
 * @return array<string, mixed>
 */
function playV2(string $basePlanId, array $extra = [], string $productId = 'zelta_pro', ?string $expiry = null): array
{
    return array_merge([
        'subscriptionState'    => 'SUBSCRIPTION_STATE_ACTIVE',
        'latestOrderId'        => 'GPA.1234-5678-9012-34567',
        'startTime'            => now()->subMinute()->toIso8601String(),
        'acknowledgementState' => 'ACKNOWLEDGEMENT_STATE_ACKNOWLEDGED',
        'lineItems'            => [[
            'productId'        => $productId,
            'expiryTime'       => $expiry ?? now()->addMonths(6)->toIso8601String(),
            'offerDetails'     => ['basePlanId' => $basePlanId],
            'autoRenewingPlan' => ['autoRenewEnabled' => true],
        ]],
    ], $extra);
}

/**
 * Answer Play Developer API reads from a fixed token → answer list.
 *
 * @param array<string, array<string, mixed>> $answers
 */
function fakePlay(array $answers): void
{
    // Credentials present: the local bypass is off and GooglePlayApi is asked.
    config(['subscription.iap.google.service_account_json' => '{"type":"service_account"}']);
    app()->instance(GooglePlayApi::class, new class ($answers) extends GooglePlayApi {
        /** @param array<string, array<string, mixed>> $answers */
        public function __construct(private readonly array $answers)
        {
        }

        public function subscriptionV2(string $packageName, string $purchaseToken): array
        {
            if (! isset($this->answers[$purchaseToken])) {
                throw new IapVerificationException('unknown purchase token');
            }

            return $this->answers[$purchaseToken];
        }
    });
}

/**
 * @param array<string, mixed> $body
 */
function verifyAsApp(object $test, array $body, string $key): Illuminate\Testing\TestResponse
{
    return $test->postJson('/api/v1/subscription/iap/verify', $body, ['Idempotency-Key' => $key]);
}

it('verifies an Apple purchase from the receipt alone, as the app sends it', function (string $productId, string $plan): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $response = verifyAsApp($this, [
        'platform'                => 'apple_iap',
        'receipt'                 => planJws(['productId' => $productId]),
        'original_transaction_id' => 'orig-plan-001',
    ], 'iap-verify:orig-plan-001');

    $response->assertOk();
    expect(array_keys($response->json()))->toBe(['data', 'meta']);
    $data = $response->json('data');
    expect(array_keys($data))->toEqualCanonicalizing([
        'id', 'plan', 'status', 'source', 'current_period_ends_at', 'cancelled_at_period_end',
        'paused_until', 'grace_end_date', 'trial_ends_at',
    ]);
    expect($data['id'])->toBeString()->not->toBe('')
        ->and($data['plan'])->toBe($plan)
        ->and($data['status'])->toBe('active')
        ->and($data['source'])->toBe('apple_iap')
        ->and($data['current_period_ends_at'])->toBeString()
        ->and($data['cancelled_at_period_end'])->toBeFalse();

    $sub = IapSubscription::query()->where('user_id', $user->id)->sole();
    expect($sub->plan)->toBe($plan)
        ->and($sub->id)->toBe($data['id']);
})->with([
    'one month'    => ['zelta_pro_monthly', 'pro_monthly'],
    'six months'   => ['zelta_pro_semiannual', 'pro_semiannual'],
    'twelve months' => ['zelta_pro_annual', 'pro_annual'],
]);

it('reads the plan of a Google purchase from its base plan, with no productId sent', function (): void {
    fakePlay(['token-six' => playV2('semiannual')]);
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $response = verifyAsApp($this, [
        'platform'                => 'google_play',
        'receipt'                 => 'token-six',
        'original_transaction_id' => 'GPA.1234-5678-9012-34567',
    ], 'iap-verify:GPA.1234-5678-9012-34567');

    $response->assertOk()
        ->assertJsonPath('data.plan', 'pro_semiannual')
        ->assertJsonPath('data.source', 'google_play')
        ->assertJsonPath('data.status', 'active');
    expect(IapSubscription::query()->where('user_id', $user->id)->sole()->plan)->toBe('pro_semiannual');
});

it('refuses a productId that disagrees with the Apple receipt and stores nothing', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    verifyAsApp($this, [
        'platform'                => 'apple_iap',
        'receipt'                 => planJws(['productId' => 'zelta_pro_monthly']),
        'original_transaction_id' => 'orig-plan-001',
        'product_id'              => 'zelta_pro_annual',
    ], 'iap-verify:orig-plan-001')
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'ERR_SUB_001');

    expect(IapSubscription::query()->count())->toBe(0)
        ->and(IapReceipt::query()->count())->toBe(0)
        ->and(RevenueOutboxEvent::query()->count())->toBe(0);
});

it('refuses a productId that disagrees with the Google purchase and stores nothing', function (): void {
    fakePlay(['token-month' => playV2('monthly')]);
    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);

    verifyAsApp($this, [
        'platform'  => 'google_play',
        'receipt'   => 'token-month',
        'productId' => 'zelta_pro_annual',
    ], 'iap-verify:google-mismatch')
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'ERR_SUB_001');

    expect(IapSubscription::query()->count())->toBe(0);
});

it('refuses a receipt for a product or base plan it does not sell', function (): void {
    fakePlay(['token-weekly' => playV2('weekly')]);
    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);

    verifyAsApp($this, [
        'platform'                => 'apple_iap',
        'receipt'                 => planJws(['productId' => 'zelta_pro_quarterly']),
        'original_transaction_id' => 'orig-plan-001',
    ], 'iap-verify:orig-plan-001')
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'ERR_SUB_001');

    verifyAsApp($this, [
        'platform' => 'google_play',
        'receipt'  => 'token-weekly',
    ], 'iap-verify:weekly')
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'ERR_SUB_001');

    expect(IapSubscription::query()->count())->toBe(0);
});

it('still accepts the older request with a matching camelCase productId', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    verifyAsApp($this, [
        'platform'              => 'apple_iap',
        'receipt'               => planJws(['productId' => 'zelta_pro_annual']),
        'originalTransactionId' => 'orig-plan-001',
        'productId'             => 'zelta_pro_annual',
        'currency'              => 'EUR',
    ], 'idem-legacy-request')
        ->assertOk()
        ->assertJsonPath('data.plan', 'pro_annual');
});

it('accepts a store purchase in any currency', function (): void {
    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);

    verifyAsApp($this, [
        'platform'                => 'apple_iap',
        'receipt'                 => planJws(['currency' => 'USD']),
        'original_transaction_id' => 'orig-plan-001',
        'currency'                => 'USD',
    ], 'iap-verify:orig-plan-001')
        ->assertOk()
        ->assertJsonPath('data.plan', 'pro_monthly');
});

it('answers a replay with the same key with the same record', function (): void {
    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);
    $body = [
        'platform'                => 'apple_iap',
        'receipt'                 => planJws(),
        'original_transaction_id' => 'orig-plan-001',
    ];

    $first = verifyAsApp($this, $body, 'iap-verify:orig-plan-001')->assertOk();
    $second = verifyAsApp($this, $body, 'iap-verify:orig-plan-001')->assertOk();

    expect($second->json('data'))->toBe($first->json('data'))
        ->and(IapSubscription::query()->count())->toBe(1);
});

it('keeps one Google subscription across a new purchase token that links to the old one', function (): void {
    fakePlay([
        'token-a' => playV2('monthly', [], 'zelta_pro', now()->addMonth()->toIso8601String()),
        'token-b' => playV2('annual', [
            'linkedPurchaseToken' => 'token-a',
            'latestOrderId'       => 'GPA.9999-0000-1111-22222',
        ], 'zelta_pro', now()->addYear()->toIso8601String()),
    ]);
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $first = verifyAsApp($this, [
        'platform'                => 'google_play',
        'receipt'                 => 'token-a',
        'original_transaction_id' => 'GPA.1234-5678-9012-34567',
    ], 'iap-verify:GPA.1234-5678-9012-34567')->assertOk();

    $second = verifyAsApp($this, [
        'platform'                => 'google_play',
        'receipt'                 => 'token-b',
        'original_transaction_id' => 'GPA.9999-0000-1111-22222',
    ], 'iap-verify:GPA.9999-0000-1111-22222')->assertOk();

    expect($second->json('data.id'))->toBe($first->json('data.id'))
        ->and($second->json('data.plan'))->toBe('pro_annual');

    $sub = IapSubscription::query()->where('user_id', $user->id)->sole();
    expect($sub->plan)->toBe('pro_annual')
        ->and($sub->google_purchase_token_hash)->toBe(hash_hmac('sha256', 'token-b', 'test-pepper'))
        ->and($sub->current_period_ends_at?->isAfter(now()->addMonths(11)))->toBeTrue();
});

it('keeps one Google subscription when a renewal is verified again with a suffixed order id', function (): void {
    fakePlay(['token-a' => playV2('monthly')]);
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    verifyAsApp($this, [
        'platform'                => 'google_play',
        'receipt'                 => 'token-a',
        'original_transaction_id' => 'GPA.1234-5678-9012-34567',
    ], 'iap-verify:GPA.1234-5678-9012-34567')->assertOk();

    fakePlay(['token-a' => playV2('monthly', ['latestOrderId' => 'GPA.1234-5678-9012-34567..0'])]);

    verifyAsApp($this, [
        'platform'                => 'google_play',
        'receipt'                 => 'token-a',
        'original_transaction_id' => 'GPA.1234-5678-9012-34567..0',
    ], 'iap-verify:GPA.1234-5678-9012-34567..0')
        ->assertOk()
        ->assertJsonPath('data.plan', 'pro_monthly');

    expect(IapSubscription::query()->count())->toBe(1);
});

it('moves an Apple subscription to the plan of a newer transaction in the same chain', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    verifyAsApp($this, [
        'platform'                => 'apple_iap',
        'receipt'                 => planJws(),
        'original_transaction_id' => 'orig-plan-001',
    ], 'iap-verify:orig-plan-001')->assertOk();

    verifyAsApp($this, [
        'platform' => 'apple_iap',
        'receipt'  => planJws([
            'transactionId' => 'tx-plan-002',
            'productId'     => 'zelta_pro_annual',
            'expiresDate'   => now()->addYear()->getTimestampMs(),
        ]),
        'original_transaction_id' => 'orig-plan-001',
    ], 'iap-verify:orig-plan-001:2')
        ->assertOk()
        ->assertJsonPath('data.plan', 'pro_annual');

    expect(IapSubscription::query()->sole()->plan)->toBe('pro_annual');
});

it('brings back an expired Apple subscription when a newer purchase in the chain is verified', function (): void {
    $user = User::factory()->create();
    IapSubscription::query()->create([
        'id'                      => (string) Str::uuid(),
        'user_id'                 => $user->id,
        'store'                   => 'apple',
        'tier'                    => 'pro',
        'plan'                    => 'pro_monthly',
        'status'                  => 'expired',
        'original_transaction_id' => 'orig-plan-001',
        'current_period_ends_at'  => now()->subWeek(),
    ]);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    verifyAsApp($this, [
        'platform'                => 'apple_iap',
        'receipt'                 => planJws(['transactionId' => 'tx-plan-003']),
        'original_transaction_id' => 'orig-plan-001',
    ], 'iap-verify:orig-plan-001')
        ->assertOk()
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('meta.reactivated', true);

    expect(IapSubscription::query()->sole()->status)->toBe('active');
});

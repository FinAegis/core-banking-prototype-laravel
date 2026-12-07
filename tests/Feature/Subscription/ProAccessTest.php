<?php

declare(strict_types=1);

use App\Domain\Pricing\Services\FeeResolverService;
use App\Domain\Subscription\Events\SubscriptionTierChanged;
use App\Domain\Subscription\Models\IapSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeGooglePlay;

/*
 * A store subscription gives Pro (the tier, the fees, the entitlements and
 * the record's status) only while it gives access: active, trialing or in a
 * grace period, with the period end (the grace end in grace) still ahead.
 * On hold and paused give no Pro.
 */

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    config([
        'subscription.iap.apple.bundle_id'         => 'app.zelta',
        'subscription.iap.google.package_name'     => 'app.zelta',
        'subscription.iap.google.webhook_audience' => '',
        'subscription.iap.receipt_pepper'          => 'test-pepper',
    ]);
});

/**
 * @param array<model-property<IapSubscription>, mixed> $attributes
 */
function accessRow(User $user, array $attributes = []): IapSubscription
{
    $sub = new IapSubscription();
    $sub->forceFill(array_merge([
        'id'                      => (string) Str::uuid(),
        'user_id'                 => $user->id,
        'store'                   => 'apple',
        'tier'                    => 'pro',
        'plan'                    => 'pro_monthly',
        'status'                  => 'active',
        'original_transaction_id' => 'access-' . Str::random(8),
        'current_period_ends_at'  => now()->addWeek(),
        'cancel_at_period_end'    => false,
    ], $attributes))->save();

    return $sub;
}

function accessTier(User $user): string
{
    app(FeeResolverService::class)->flush($user);

    return app(FeeResolverService::class)->resolve($user)->tierName;
}

it('gives free fees and no Pro to a Google subscription on hold', function (): void {
    $user = User::factory()->create();
    $sub = accessRow($user, [
        'store'                         => 'google',
        'original_transaction_id'       => null,
        'play_subscription_resource_id' => hash('sha256', 'token-hold'),
        'google_purchase_token_hash'    => hash_hmac('sha256', 'token-hold', 'test-pepper'),
    ]);
    FakeGooglePlay::answer(['token-hold' => FakeGooglePlay::v2('monthly', ['subscriptionState' => 'SUBSCRIPTION_STATE_ON_HOLD'])]);
    $rtdn = ['subscriptionNotification' => ['notificationType' => 5, 'purchaseToken' => 'token-hold', 'subscriptionId' => 'zelta_pro']];
    $this->postJson('/api/webhooks/google/play', [
        'message' => ['data' => base64_encode((string) json_encode($rtdn)), 'messageId' => (string) Str::uuid()],
    ])->assertOk();

    expect($sub->refresh()->status)->toBe('paused')
        ->and(accessTier($user))->toBe('free');

    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $this->getJson('/api/v1/subscription/me')->assertOk()->assertJsonPath('data.status', 'paused');
    $this->getJson('/api/v1/me/entitlements')->assertOk()->assertJsonPath('data.tier', 'free');
});

it('reads Google on hold as paused when the app verifies it', function (): void {
    $user = User::factory()->create();
    FakeGooglePlay::answer(['token-hold-2' => FakeGooglePlay::v2('monthly', ['subscriptionState' => 'SUBSCRIPTION_STATE_ON_HOLD'])]);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->postJson('/api/v1/subscription/iap/verify', ['platform' => 'google_play', 'receipt' => 'token-hold-2'], [
        'Idempotency-Key' => 'iap-verify:GPA.0000-hold',
    ])->assertOk()->assertJsonPath('data.status', 'paused');

    expect(accessTier($user))->toBe('free');
});

it('gives free fees once the period end of a subscription never reported as ended has passed', function (): void {
    $user = User::factory()->create();
    accessRow($user, ['current_period_ends_at' => now()->addHour()]);
    expect(accessTier($user))->toBe('pro');

    $this->travel(2)->hours();

    expect(accessTier($user))->toBe('free');
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $this->getJson('/api/v1/subscription/me')->assertOk()->assertExactJson(['data' => null]);
    $this->getJson('/api/v1/me/entitlements')->assertOk()->assertJsonPath('data.tier', 'free');
});

it('gives no Pro to a failed renewal outside a grace period', function (): void {
    $user = User::factory()->create();
    accessRow($user, ['status' => 'past_due', 'current_period_ends_at' => now()->subDay()]);

    expect(accessTier($user))->toBe('free');
});

it('keeps Pro during a grace period until the grace end', function (): void {
    $user = User::factory()->create();
    $sub = accessRow($user, ['status' => 'grace_period', 'current_period_ends_at' => now()->addDays(3)]);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    expect(accessTier($user))->toBe('pro');
    $this->getJson('/api/v1/subscription/me')
        ->assertOk()
        ->assertJsonPath('data.status', 'payment_failed_in_grace')
        ->assertJsonPath('data.grace_end_date', $sub->current_period_ends_at?->toIso8601String());
});

it('moves an Apple subscription into its grace period, with the grace end as the period end', function (): void {
    $user = User::factory()->create();
    $sub = accessRow($user, ['current_period_ends_at' => now()->subMinute()]);
    $graceEnd = now()->addDays(6)->startOfSecond();

    $this->postJson('/api/webhooks/apple/notifications', [
        'notificationType' => 'DID_FAIL_TO_RENEW',
        'subtype'          => 'GRACE_PERIOD',
        'notificationUUID' => (string) Str::uuid(),
        'data'             => [
            'transactionInfo' => ['originalTransactionId' => $sub->original_transaction_id, 'productId' => 'zelta_pro_monthly'],
            'renewalInfo'     => ['originalTransactionId' => $sub->original_transaction_id, 'gracePeriodExpiresDate' => $graceEnd->getTimestampMs()],
        ],
    ])->assertOk();

    $sub->refresh();
    expect($sub->status)->toBe('grace_period')
        ->and($sub->current_period_ends_at?->equalTo($graceEnd))->toBeTrue()
        ->and(accessTier($user))->toBe('pro');
});

it('forgets the cached fee tier after a verify', function (): void {
    $user = User::factory()->create();
    $fees = app(FeeResolverService::class);
    expect($fees->resolve($user)->tierName)->toBe('free');

    FakeGooglePlay::answer(['token-fees' => FakeGooglePlay::v2('monthly')]);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $this->postJson('/api/v1/subscription/iap/verify', ['platform' => 'google_play', 'receipt' => 'token-fees'], [
        'Idempotency-Key' => 'iap-verify:GPA.0000-fees',
    ])->assertOk();

    expect(app(FeeResolverService::class)->resolve($user)->tierName)->toBe('pro');
});

it('forgets the cached fee tier when the subscription tier changes', function (): void {
    $user = User::factory()->create();
    $sub = accessRow($user);
    expect(app(FeeResolverService::class)->resolve($user)->tierName)->toBe('pro');

    $sub->forceFill(['status' => 'expired'])->save();
    event(new SubscriptionTierChanged(userId: (int) $user->id, source: 'test'));

    expect(app(FeeResolverService::class)->resolve($user)->tierName)->toBe('free');
});

it('refuses a new Apple purchase that has already ended, like Google', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $enc = static fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
    $jws = $enc((string) json_encode(['alg' => 'ES256'])) . '.' . $enc((string) json_encode([
        'bundleId'              => 'app.zelta',
        'originalTransactionId' => 'access-ended-0001',
        'transactionId'         => 'access-ended-0001',
        'productId'             => 'zelta_pro_monthly',
        'currency'              => 'USD',
        'price'                 => 7990,
        'purchaseDate'          => now()->subMonths(2)->getTimestampMs(),
        'expiresDate'           => now()->subMonth()->getTimestampMs(),
        'environment'           => 'Sandbox',
    ])) . '.' . $enc('sig');

    $this->postJson('/api/v1/subscription/iap/verify', [
        'platform'                => 'apple_iap',
        'receipt'                 => $jws,
        'original_transaction_id' => 'access-ended-0001',
    ], ['Idempotency-Key' => 'iap-verify:access-ended-0001'])
        ->assertStatus(409)
        ->assertJsonPath('error.conflict.kind', 'stale_receipt');

    expect(IapSubscription::query()->count())->toBe(0);
});

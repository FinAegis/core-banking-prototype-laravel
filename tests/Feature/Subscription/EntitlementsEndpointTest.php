<?php

declare(strict_types=1);

use App\Domain\Subscription\Models\IapSubscription;
use App\Domain\Subscription\Models\TrialCardFingerprint;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeGooglePlay;

/*
 * GET /api/v1/me/entitlements and GET /api/v1/subscription/me in the shapes
 * the app parses (finaegis-mobile src/services/api/entitlements.ts and
 * subscription.ts). The client unwraps {data} and camelizes keys.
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
        'services.stripe.subscription_prices'          => [
            'monthly_pro' => 'price_monthly_test',
            'annual_pro'  => 'price_annual_test',
        ],
    ]);
});

/**
 * @param array<model-property<IapSubscription>, mixed> $attributes
 */
function iapRowFor(User $user, array $attributes = []): IapSubscription
{
    $sub = new IapSubscription();
    $sub->forceFill(array_merge([
        'id'                      => (string) Str::uuid(),
        'user_id'                 => $user->id,
        'store'                   => 'apple',
        'tier'                    => 'pro',
        'plan'                    => 'pro_semiannual',
        'status'                  => 'active',
        'original_transaction_id' => 'ent-tx-' . Str::random(6),
        'current_period_ends_at'  => now()->addMonths(6)->startOfSecond(),
        'cancel_at_period_end'    => false,
    ], $attributes))->save();

    return $sub;
}

function stripeSubscriptionFor(User $user, string $price, string $status = 'active', ?Carbon\CarbonInterface $endsAt = null): void
{
    Illuminate\Support\Facades\DB::table('subscriptions')->insert([
        'user_id'       => $user->id,
        'type'          => 'default',
        'stripe_id'     => 'sub_' . Str::random(10),
        'stripe_status' => $status,
        'stripe_price'  => $price,
        'quantity'      => 1,
        'ends_at'       => $endsAt,
        'created_at'    => now(),
        'updated_at'    => now(),
    ]);
}

it('answers the free plan with a null record and free entitlements', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->getJson('/api/v1/subscription/me')
        ->assertOk()
        ->assertExactJson(['data' => null]);

    $this->getJson('/api/v1/me/entitlements')
        ->assertOk()
        ->assertExactJson(['data' => [
            'version'        => 1,
            'tier'           => 'free',
            'features'       => ['analytics_export' => false, 'priority_support' => false],
            'trial_eligible' => true,
            'expires_at'     => null,
            'period'         => null,
            'auto_renew'     => null,
        ]]);
});

it('answers a six-month Apple subscription as pro_semiannual everywhere', function (): void {
    $user = User::factory()->create();
    $sub = iapRowFor($user);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->getJson('/api/v1/subscription/me')
        ->assertOk()
        ->assertExactJson(['data' => [
            'id'                      => $sub->id,
            'plan'                    => 'pro_semiannual',
            'status'                  => 'active',
            'source'                  => 'apple_iap',
            'current_period_ends_at'  => $sub->current_period_ends_at?->toIso8601String(),
            'cancelled_at_period_end' => false,
            'paused_until'            => null,
            'grace_end_date'          => null,
            'trial_ends_at'           => null,
        ]]);

    $this->getJson('/api/v1/me/entitlements')
        ->assertOk()
        ->assertExactJson(['data' => [
            'version'        => 1,
            'tier'           => 'pro',
            'features'       => ['analytics_export' => true, 'priority_support' => true],
            'trial_eligible' => false,
            'expires_at'     => $sub->current_period_ends_at?->toIso8601String(),
            'period'         => 'semiannual',
            'auto_renew'     => true,
        ]]);
});

it('answers a Stripe annual subscription as pro_annual', function (): void {
    $user = User::factory()->create();
    stripeSubscriptionFor($user, 'price_annual_test');
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->getJson('/api/v1/subscription/me')
        ->assertOk()
        ->assertJsonPath('data.plan', 'pro_annual')
        ->assertJsonPath('data.source', 'stripe_web')
        ->assertJsonPath('data.status', 'active');

    $this->getJson('/api/v1/me/entitlements')
        ->assertOk()
        ->assertJsonPath('data.tier', 'pro')
        ->assertJsonPath('data.period', 'annual');
});

it('answers a subscription cancelled at the period end as such, without renewal', function (): void {
    $user = User::factory()->create();
    iapRowFor($user, ['cancel_at_period_end' => true]);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->getJson('/api/v1/subscription/me')
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled_at_period_end')
        ->assertJsonPath('data.cancelled_at_period_end', true);

    $this->getJson('/api/v1/me/entitlements')
        ->assertOk()
        ->assertJsonPath('data.tier', 'pro')
        ->assertJsonPath('data.auto_renew', false);
});

it('answers a payment problem in grace as payment_failed_in_grace', function (): void {
    $user = User::factory()->create();
    $sub = iapRowFor($user, ['store' => 'google', 'original_transaction_id' => null, 'status' => 'grace_period']);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->getJson('/api/v1/subscription/me')
        ->assertOk()
        ->assertJsonPath('data.status', 'payment_failed_in_grace')
        ->assertJsonPath('data.source', 'google_play')
        ->assertJsonPath('data.grace_end_date', $sub->current_period_ends_at?->toIso8601String());
});

it('answers an ended subscription as the free plan, no longer eligible for a trial', function (): void {
    $user = User::factory()->create();
    iapRowFor($user, ['status' => 'expired', 'current_period_ends_at' => now()->subDay()]);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->getJson('/api/v1/subscription/me')->assertOk()->assertExactJson(['data' => null]);

    $this->getJson('/api/v1/me/entitlements')
        ->assertOk()
        ->assertJsonPath('data.tier', 'free')
        ->assertJsonPath('data.trial_eligible', false);
});

it('takes the trial away from a user whose card already had a trial', function (): void {
    $user = User::factory()->create();
    TrialCardFingerprint::query()->create([
        'fingerprint_hash' => hash('sha256', 'card'),
        'first_user_id'    => $user->id,
        'last_user_id'     => $user->id,
        'first_used_at'    => now(),
        'last_used_at'     => now(),
        'trial_user_count' => 1,
    ]);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    expect($this->getJson('/api/v1/me/entitlements')->assertOk()->json('data.trial_eligible'))->toBeFalse();
});

it('takes the trial away from a user who ever had a Stripe subscription', function (): void {
    $user = User::factory()->create();
    stripeSubscriptionFor($user, 'price_monthly_test', 'canceled', now()->subMonth());
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $response = $this->getJson('/api/v1/me/entitlements')->assertOk();
    expect($response->json('data.trial_eligible'))->toBeFalse()
        ->and($response->json('data.tier'))->toBe('free');
});

it('requires sign-in for entitlements', function (): void {
    $this->getJson('/api/v1/me/entitlements')->assertUnauthorized();
});

it('shows a plan switch reported only by a store notification without a new verify', function (): void {
    $user = User::factory()->create();
    iapRowFor($user, [
        'store'                         => 'google',
        'original_transaction_id'       => null,
        'plan'                          => 'pro_monthly',
        'play_subscription_resource_id' => hash('sha256', 'token-a'),
        'google_purchase_token_hash'    => hash_hmac('sha256', 'token-a', 'test-pepper'),
    ]);
    FakeGooglePlay::answer([
        'token-b' => FakeGooglePlay::v2('annual', ['linkedPurchaseToken' => 'token-a'], 'zelta_pro', now()->addYear()->toIso8601String()),
    ]);
    $rtdn = ['subscriptionNotification' => ['notificationType' => 4, 'purchaseToken' => 'token-b', 'subscriptionId' => 'zelta_pro']];
    $this->postJson('/api/webhooks/google/play', [
        'message' => ['data' => base64_encode((string) json_encode($rtdn)), 'messageId' => (string) Str::uuid()],
    ])->assertOk();

    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $this->getJson('/api/v1/subscription/me')->assertOk()->assertJsonPath('data.plan', 'pro_annual');
    $this->getJson('/api/v1/me/entitlements')->assertOk()->assertJsonPath('data.period', 'annual');
});

it('accepts the app plan names and the older ones on a Stripe plan change', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    // No Stripe subscription: the request passes validation and the service
    // answers that there is nothing to change.
    foreach (['pro_monthly', 'pro_annual', 'monthly_pro', 'annual_pro'] as $i => $plan) {
        $response = $this->postJson('/api/v1/subscription/change-plan', ['plan' => $plan], [
            'Idempotency-Key' => 'change-plan:none:' . $plan . ':' . $i . 'xxxxxx',
        ]);
        expect($response->status())->not->toBe(422);
    }

    $this->postJson('/api/v1/subscription/change-plan', ['plan' => 'pro_weekly'], [
        'Idempotency-Key' => 'change-plan:none:pro_weekly:xxxxxx',
    ])->assertStatus(422);
});

it('gives a paused subscription without a period end its pause date, and no record when there is neither', function (): void {
    // The app drops a record whose current_period_ends_at is not a string:
    // a paused person would then be sent to the paywall.
    $user = User::factory()->create();
    $pausedUntil = now()->addMonth()->startOfSecond();
    iapRowFor($user, [
        'store'                  => 'google',
        'status'                 => 'paused',
        'current_period_ends_at' => null,
        'paused_until'           => $pausedUntil,
    ]);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $data = $this->getJson('/api/v1/subscription/me')->assertOk()->json('data');
    expect($data['status'])->toBe('paused')
        ->and($data['current_period_ends_at'])->toBe($pausedUntil->toIso8601String());

    $other = User::factory()->create();
    iapRowFor($other, [
        'store'                  => 'google',
        'status'                 => 'paused',
        'current_period_ends_at' => null,
        'paused_until'           => null,
    ]);
    Sanctum::actingAs($other, ['read', 'write', 'delete']);

    $this->getJson('/api/v1/subscription/me')->assertOk()->assertExactJson(['data' => null]);
});

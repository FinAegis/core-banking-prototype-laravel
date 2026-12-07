<?php

declare(strict_types=1);

use App\Domain\Subscription\Models\IapSubscription;
use App\Domain\Subscription\Projections\SubscriptionProjection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\FakeGooglePlay;

/*
 * A plan switch the app never verifies (made in the store's own settings)
 * reaches us only as a store notification. The plan on file must follow it.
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

function appleRowForPlan(User $user, string $plan = 'pro_monthly'): IapSubscription
{
    return IapSubscription::query()->create([
        'id'                      => (string) Str::uuid(),
        'user_id'                 => $user->id,
        'store'                   => 'apple',
        'tier'                    => 'pro',
        'plan'                    => $plan,
        'status'                  => 'active',
        'original_transaction_id' => 'plan-switch-tx',
        'current_period_ends_at'  => now()->addWeek(),
        'cancel_at_period_end'    => false,
    ]);
}

/**
 * @return array<string, mixed>
 */
function appleSwitchNotification(string $type, ?string $subtype, string $productId, ?int $expiresMs = null): array
{
    return [
        'notificationType' => $type,
        'subtype'          => $subtype,
        'notificationUUID' => (string) Str::uuid(),
        'data'             => [
            'transactionInfo' => [
                'originalTransactionId' => 'plan-switch-tx',
                'transactionId'         => 'plan-switch-tx-' . Str::random(6),
                'productId'             => $productId,
                'currency'              => 'USD',
                'price'                 => 4788,
                'expiresDate'           => $expiresMs ?? now()->addYear()->getTimestampMs(),
            ],
        ],
    ];
}

function recordPlanFor(User $user): ?string
{
    return app(SubscriptionProjection::class)->record($user)['plan'] ?? null;
}

it('moves an Apple subscription to the new plan on an upgrade notification', function (): void {
    $user = User::factory()->create();
    $sub = appleRowForPlan($user);

    $this->postJson('/api/webhooks/apple/notifications', appleSwitchNotification('DID_CHANGE_RENEWAL_PREF', 'UPGRADE', 'zelta_pro_annual'))
        ->assertOk();

    expect($sub->refresh()->plan)->toBe('pro_annual')
        ->and($sub->current_period_ends_at?->isAfter(now()->addMonths(11)))->toBeTrue()
        ->and(recordPlanFor($user))->toBe('pro_annual');
});

it('keeps the current Apple plan on a downgrade that starts at the next renewal', function (): void {
    $user = User::factory()->create();
    $sub = appleRowForPlan($user, 'pro_annual');

    // A downgrade notification carries the transaction still running.
    $this->postJson('/api/webhooks/apple/notifications', appleSwitchNotification('DID_CHANGE_RENEWAL_PREF', 'DOWNGRADE', 'zelta_pro_annual'))
        ->assertOk();

    expect($sub->refresh()->plan)->toBe('pro_annual');
});

it('moves an Apple subscription to the plan of the renewal', function (): void {
    $user = User::factory()->create();
    $sub = appleRowForPlan($user, 'pro_annual');

    $this->postJson('/api/webhooks/apple/notifications', appleSwitchNotification('DID_RENEW', null, 'zelta_pro_semiannual', now()->addMonths(6)->getTimestampMs()))
        ->assertOk();

    expect($sub->refresh()->plan)->toBe('pro_semiannual')
        ->and(recordPlanFor($user))->toBe('pro_semiannual');
});

it('sets the plan on an Apple resubscribe', function (): void {
    $user = User::factory()->create();
    $sub = appleRowForPlan($user);
    $sub->forceFill(['cancel_at_period_end' => true])->save();

    $this->postJson('/api/webhooks/apple/notifications', appleSwitchNotification('SUBSCRIBED', 'RESUBSCRIBE', 'zelta_pro_annual'))
        ->assertOk();

    expect($sub->refresh()->plan)->toBe('pro_annual')
        ->and($sub->cancel_at_period_end)->toBeFalse();
});

it('leaves the Apple plan alone for a product it does not sell', function (): void {
    $user = User::factory()->create();
    $sub = appleRowForPlan($user);

    $this->postJson('/api/webhooks/apple/notifications', appleSwitchNotification('DID_RENEW', null, 'something_else'))
        ->assertOk();

    expect($sub->refresh()->plan)->toBe('pro_monthly');
});

/**
 * @return array<string, mixed>
 */
function playNotification(int $type, string $token): array
{
    $rtdn = [
        'subscriptionNotification' => [
            'notificationType' => $type,
            'purchaseToken'    => $token,
            'subscriptionId'   => 'zelta_pro',
        ],
    ];

    return [
        'message' => [
            'data'      => base64_encode((string) json_encode($rtdn)),
            'messageId' => (string) Str::uuid(),
        ],
        'subscription' => 'projects/test/subscriptions/zelta-rtdn',
    ];
}

function googleRowForPlan(User $user, string $token, string $plan = 'pro_monthly'): IapSubscription
{
    return IapSubscription::query()->create([
        'id'                            => (string) Str::uuid(),
        'user_id'                       => $user->id,
        'store'                         => 'google',
        'tier'                          => 'pro',
        'plan'                          => $plan,
        'status'                        => 'active',
        'play_subscription_resource_id' => hash('sha256', $token),
        'google_purchase_token_hash'    => hash_hmac('sha256', $token, 'test-pepper'),
        'current_period_ends_at'        => now()->addWeek(),
        'cancel_at_period_end'          => false,
    ]);
}

it('moves a Google subscription to the new plan when a linked purchase is notified', function (): void {
    $user = User::factory()->create();
    $sub = googleRowForPlan($user, 'token-a');
    FakeGooglePlay::answer([
        'token-b' => FakeGooglePlay::v2('annual', ['linkedPurchaseToken' => 'token-a'], 'zelta_pro', now()->addYear()->toIso8601String()),
    ]);

    $this->postJson('/api/webhooks/google/play', playNotification(4, 'token-b'))->assertOk();

    $sub->refresh();
    expect($sub->plan)->toBe('pro_annual')
        ->and($sub->google_purchase_token_hash)->toBe(hash_hmac('sha256', 'token-b', 'test-pepper'))
        ->and(IapSubscription::query()->count())->toBe(1)
        ->and(recordPlanFor($user))->toBe('pro_annual');
});

it('moves a Google subscription to the base plan of the renewal', function (): void {
    $user = User::factory()->create();
    $sub = googleRowForPlan($user, 'token-a', 'pro_annual');
    FakeGooglePlay::answer(['token-a' => FakeGooglePlay::v2('semiannual')]);

    $this->postJson('/api/webhooks/google/play', playNotification(2, 'token-a'))->assertOk();

    expect($sub->refresh()->plan)->toBe('pro_semiannual')
        ->and(recordPlanFor($user))->toBe('pro_semiannual');
});

it('ignores a notification for a Google token the subscription has moved past', function (): void {
    $user = User::factory()->create();
    // The row came from token-a and has since moved to token-b.
    $sub = googleRowForPlan($user, 'token-a', 'pro_annual');
    $sub->forceFill(['google_purchase_token_hash' => hash_hmac('sha256', 'token-b', 'test-pepper')])->save();
    FakeGooglePlay::answer([
        'token-a' => FakeGooglePlay::v2('monthly', ['subscriptionState' => 'SUBSCRIPTION_STATE_EXPIRED'], 'zelta_pro', now()->subMinute()->toIso8601String()),
    ]);

    $this->postJson('/api/webhooks/google/play', playNotification(13, 'token-a'))->assertOk();

    expect($sub->refresh()->status)->toBe('active')
        ->and($sub->plan)->toBe('pro_annual');
});

<?php

declare(strict_types=1);

use App\Domain\Subscription\Models\IapReceipt;
use App\Domain\Subscription\Models\IapSubscription;
use App\Domain\Subscription\Models\IapSubscriptionEvent;
use App\Domain\Subscription\Projections\SubscriptionProjection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    config(['subscription.iap.receipt_pepper' => 'test-pepper']);
});

it('never moves the period end back on an old DID_RENEW delivered again', function (): void {
    $user = User::factory()->create();
    $end = now()->addMonths(2)->startOfSecond();
    $sub = IapSubscription::query()->create([
        'id'                      => (string) Str::uuid(),
        'user_id'                 => $user->id,
        'store'                   => 'apple',
        'tier'                    => 'pro',
        'plan'                    => 'pro_monthly',
        'status'                  => 'active',
        'original_transaction_id' => 'minor-renew-0001',
        'current_period_ends_at'  => $end,
    ]);

    $this->postJson('/api/webhooks/apple/notifications', [
        'notificationType' => 'DID_RENEW',
        'notificationUUID' => (string) Str::uuid(),
        'data'             => ['transactionInfo' => [
            'originalTransactionId' => 'minor-renew-0001',
            'transactionId'         => 'minor-renew-old',
            'productId'             => 'zelta_pro_monthly',
            'price'                 => 7990,
            'currency'              => 'USD',
            'expiresDate'           => now()->addMonth()->getTimestampMs(),
        ]],
    ])->assertOk();

    expect($sub->refresh()->current_period_ends_at?->equalTo($end))->toBeTrue();
});

function legacyGoogleRow(User $user): IapSubscription
{
    $sub = IapSubscription::query()->create([
        'id'                            => (string) Str::uuid(),
        'user_id'                       => $user->id,
        'store'                         => 'google',
        'tier'                          => 'pro',
        'plan'                          => null,
        'status'                        => 'active',
        'play_subscription_resource_id' => hash('sha256', 'legacy-' . $user->id),
        'current_period_ends_at'        => now()->addMonths(6),
    ]);
    IapReceipt::query()->create([
        'user_id'              => $user->id,
        'iap_subscription_id'  => $sub->id,
        'store'                => 'google',
        'product_id'           => 'zelta_pro',
        'tier'                 => 'pro',
        'environment'          => 'production',
        'amount_smallest_unit' => 0,
        'amount_decimals'      => 6,
        'amount_currency'      => 'USD',
    ]);

    return $sub;
}

it('reads the plan of an older Google row from its stored base plan', function (): void {
    $user = User::factory()->create();
    $sub = legacyGoogleRow($user);
    IapSubscriptionEvent::query()->create([
        'id'                => (string) Str::uuid(),
        'aggregate_uuid'    => $sub->id,
        'aggregate_version' => 1,
        'event_class'       => 'GoogleSubscriptionVerified',
        'event_payload'     => ['productId' => 'zelta_pro', 'basePlanId' => 'semiannual'],
        'metadata'          => [],
        'created_at'        => now()->format('Y-m-d H:i:s.u'),
    ]);

    expect(app(SubscriptionProjection::class)->record($user)['plan'] ?? null)->toBe('pro_semiannual');
});

it('leaves an older Google row without a stored base plan as it is', function (): void {
    $user = User::factory()->create();
    legacyGoogleRow($user);

    expect(app(SubscriptionProjection::class)->record($user))->toBeNull();
});

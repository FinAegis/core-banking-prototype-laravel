<?php

declare(strict_types=1);

use App\Domain\Pricing\Services\FeeResolverService;
use App\Domain\Subscription\Iap\IapSubscriptionService;
use App\Domain\Subscription\Jobs\ProjectRevenueOutbox;
use App\Domain\Subscription\Models\IapReceipt;
use App\Domain\Subscription\Models\IapSubscription;
use App\Domain\Subscription\Models\RevenueEvent;
use App\Domain\Subscription\Models\RevenueOutboxEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeGooglePlay;

/*
 * Pro bought in a store must count like Pro bought on the web: the Pro fee
 * tier, and one income record per purchase.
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

it('gives a store-bought Pro user the Pro fee tier', function (): void {
    $pro = User::factory()->create();
    IapSubscription::query()->create([
        'id'                      => (string) Str::uuid(),
        'user_id'                 => $pro->id,
        'store'                   => 'apple',
        'tier'                    => 'pro',
        'plan'                    => 'pro_annual',
        'status'                  => 'active',
        'original_transaction_id' => 'fee-tier-tx',
        'current_period_ends_at'  => now()->addYear(),
    ]);
    $free = User::factory()->create();

    $resolver = app(FeeResolverService::class);

    expect($resolver->resolve($pro)->tierName)->toBe('pro')
        ->and($resolver->resolve($free)->tierName)->toBe('free');
});

/**
 * @param array<string, mixed> $payload
 */
function storeOutboxRow(string $sourceType, string $eventId, string $kind, array $payload = []): RevenueOutboxEvent
{
    return app(App\Domain\Subscription\Services\SubscriptionService::class)->enqueueRevenueOutbox(
        sourceType: $sourceType,
        eventId: $eventId,
        eventKind: $kind,
        payload: array_merge([
            'userId'       => User::factory()->create()->id,
            'aggregateId'  => (string) Str::uuid(),
            'amount'       => 7990,
            'decimals'     => 3,
            'denomination' => 'USD',
            'emittedAt'    => now()->toIso8601String(),
        ], $payload),
    );
}

it('records an Apple and a Google purchase as subscription income, once each', function (string $source): void {
    $row = storeOutboxRow($source, 'verify:purchase-1', 'iap_subscription_initial');

    (new ProjectRevenueOutbox($row->id))->handle();

    $events = RevenueEvent::query()->where('source_type', $source)->get();
    expect($events)->toHaveCount(1)
        ->and($events->first()->event_type)->toBe(RevenueEvent::TYPE_SUBSCRIPTION_INITIAL)
        ->and($events->first()->amount)->toBe(7990)
        ->and($events->first()->amount_decimals)->toBe(3)
        ->and($row->refresh()->status)->toBe(RevenueOutboxEvent::STATUS_DELIVERED);
})->with(['apple' => [RevenueOutboxEvent::SOURCE_APPLE_IAP], 'google' => [RevenueOutboxEvent::SOURCE_GOOGLE_PLAY]]);

it('maps store renewals and refunds to income events', function (): void {
    $renewal = storeOutboxRow(RevenueOutboxEvent::SOURCE_APPLE_IAP, 'apple:renewal-1', 'iap_subscription_renewal');
    $refund = storeOutboxRow(RevenueOutboxEvent::SOURCE_GOOGLE_PLAY, 'google:refund-1', 'iap_refund', ['amount' => -7990]);

    (new ProjectRevenueOutbox())->handle();

    expect(RevenueEvent::query()->where('source_event_id', $renewal->source_event_id)->value('event_type'))
        ->toBe(RevenueEvent::TYPE_SUBSCRIPTION_RENEWAL)
        ->and(RevenueEvent::query()->where('source_event_id', $refund->source_event_id)->value('event_type'))
        ->toBe(RevenueEvent::TYPE_REFUND);
});

it('records nothing more when the same store event is delivered again', function (): void {
    $row = storeOutboxRow(RevenueOutboxEvent::SOURCE_APPLE_IAP, 'verify:purchase-2', 'iap_subscription_initial', [
        'denomination' => 'EUR',
        'decimals'     => 3,
        'amount'       => 5990,
    ]);
    $userId = (int) $row->payload['userId'];
    (new ProjectRevenueOutbox($row->id))->handle();
    $spendAfterFirst = (int) User::query()->whereKey($userId)->value('lifetime_spend_cents');

    // The same event arrives again (a store retry or a second verify).
    $again = storeOutboxRow(RevenueOutboxEvent::SOURCE_APPLE_IAP, 'verify:purchase-2', 'iap_subscription_initial', [
        'userId'       => $userId,
        'denomination' => 'EUR',
        'decimals'     => 3,
        'amount'       => 5990,
    ]);
    (new ProjectRevenueOutbox($again->id))->handle();

    expect(RevenueEvent::query()->where('source_event_id', 'verify:purchase-2')->count())->toBe(1)
        ->and($spendAfterFirst)->toBe(599)
        ->and((int) User::query()->whereKey($userId)->value('lifetime_spend_cents'))->toBe(599);
});

it('does not count a store purchase in another currency towards the EUR spend total', function (): void {
    $row = storeOutboxRow(RevenueOutboxEvent::SOURCE_GOOGLE_PLAY, 'verify:purchase-3', 'iap_subscription_initial', [
        'amount'       => 7_990_000,
        'decimals'     => 6,
        'denomination' => 'USD',
    ]);

    (new ProjectRevenueOutbox($row->id))->handle();

    expect((int) User::query()->whereKey((int) $row->payload['userId'])->value('lifetime_spend_cents'))->toBe(0);
});

it('writes one income row for a Google purchase seen by verify and by its notification', function (): void {
    FakeGooglePlay::answer(['token-income' => FakeGooglePlay::v2('monthly')]);
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->postJson('/api/v1/subscription/iap/verify', [
        'platform' => 'google_play',
        'receipt'  => 'token-income',
    ], ['Idempotency-Key' => 'iap-verify:GPA.0000-income'])->assertOk();

    $rtdn = ['subscriptionNotification' => ['notificationType' => 4, 'purchaseToken' => 'token-income', 'subscriptionId' => 'zelta_pro']];
    $this->postJson('/api/webhooks/google/play', [
        'message' => ['data' => base64_encode((string) json_encode($rtdn)), 'messageId' => (string) Str::uuid()],
    ])->assertOk();

    expect(RevenueOutboxEvent::query()
        ->where('source_type', RevenueOutboxEvent::SOURCE_GOOGLE_PLAY)
        ->where('event_kind', 'iap_subscription_initial')
        ->count())->toBe(1)
        ->and(RevenueOutboxEvent::query()->value('source_event_id'))
        ->toBe(IapSubscriptionService::googlePurchaseEventId('token-income'));
});

it('reads the Apple price as thousandths of the currency unit', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $enc = static fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
    $jws = $enc((string) json_encode(['alg' => 'ES256'])) . '.' . $enc((string) json_encode([
        'bundleId'              => 'app.zelta',
        'originalTransactionId' => 'price-tx-0000001',
        'transactionId'         => 'price-tx-0000001',
        'productId'             => 'zelta_pro_monthly',
        'currency'              => 'USD',
        'price'                 => 7990, // $7.99, as Apple sends it
        'purchaseDate'          => now()->subMinute()->getTimestampMs(),
        'expiresDate'           => now()->addMonth()->getTimestampMs(),
        'inAppOwnershipType'    => 'PURCHASED',
        'environment'           => 'Sandbox',
    ])) . '.' . $enc('sig');

    $this->postJson('/api/v1/subscription/iap/verify', [
        'platform'                => 'apple_iap',
        'receipt'                 => $jws,
        'original_transaction_id' => 'price-tx-0000001',
    ], ['Idempotency-Key' => 'iap-verify:price-tx-0000001'])->assertOk();

    $receipt = IapReceipt::query()->sole();
    expect($receipt->amount_smallest_unit)->toBe(7990)
        ->and($receipt->amount_decimals)->toBe(3)
        ->and(RevenueOutboxEvent::query()->sole()->payload['decimals'])->toBe(3);
});

<?php

declare(strict_types=1);

use App\Domain\Subscription\Models\IapSubscription;
use App\Domain\Subscription\Models\IapSubscriptionEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

/*
 * Verify reports what the app holds; the store notifications report what
 * the person did. A verify must never undo a cancellation, bring back a
 * refunded or revoked purchase, or change anything when it repeats a
 * transaction we already have.
 */

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    config([
        'subscription.iap.apple.bundle_id' => 'app.zelta',
        'subscription.iap.receipt_pepper'  => 'test-pepper',
    ]);
});

/**
 * @param array<string, mixed> $overrides
 */
function keepStateJws(array $overrides = []): string
{
    $enc = static fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');

    return $enc((string) json_encode(['alg' => 'ES256'])) . '.' . $enc((string) json_encode(array_merge([
        'bundleId'              => 'app.zelta',
        'originalTransactionId' => 'keep-orig-0000001',
        'transactionId'         => 'keep-tx-00000001',
        'productId'             => 'zelta_pro_monthly',
        'currency'              => 'USD',
        'price'                 => 7990,
        'purchaseDate'          => now()->subDay()->getTimestampMs(),
        'expiresDate'           => now()->addMonth()->getTimestampMs(),
        'inAppOwnershipType'    => 'PURCHASED',
        'environment'           => 'Sandbox',
    ], $overrides))) . '.' . $enc('sig');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return Illuminate\Testing\TestResponse<Symfony\Component\HttpFoundation\Response>
 */
function keepStateVerify(PHPUnit\Framework\TestCase $test, string $key, array $overrides = []): Illuminate\Testing\TestResponse
{
    return $test->postJson('/api/v1/subscription/iap/verify', [
        'platform'                => 'apple_iap',
        'receipt'                 => keepStateJws($overrides),
        'original_transaction_id' => 'keep-orig-0000001',
    ], ['Idempotency-Key' => $key]);
}

it('keeps a cancellation when the app verifies again', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    keepStateVerify($this, 'iap-verify:keep-orig-0000001')->assertOk();

    // The person turns auto-renew off in the App Store.
    IapSubscription::query()->sole()->forceFill(['cancel_at_period_end' => true])->save();

    keepStateVerify($this, 'iap-verify:keep-orig-0000001:again')
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled_at_period_end')
        ->assertJsonPath('data.cancelled_at_period_end', true);

    // A newer transaction (the last renewal before the end) keeps it too.
    keepStateVerify($this, 'iap-verify:keep-orig-0000001:newer', [
        'transactionId' => 'keep-tx-00000002',
        'purchaseDate'  => now()->subMinute()->getTimestampMs(),
        'expiresDate'   => now()->addMonths(2)->getTimestampMs(),
    ])->assertOk()->assertJsonPath('data.cancelled_at_period_end', true);

    expect(IapSubscription::query()->sole()->cancel_at_period_end)->toBeTrue();
});

it('gives no Pro for a revoked transaction', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    keepStateVerify($this, 'iap-verify:keep-orig-0000001', ['revocationDate' => now()->subHour()->getTimestampMs()])
        ->assertStatus(409)
        ->assertJsonPath('error.conflict.kind', 'stale_receipt')
        ->assertJsonPath('error.conflict.existingSubscription.source', 'apple_iap');

    expect(IapSubscription::query()->count())->toBe(0);
    $this->getJson('/api/v1/me/entitlements')->assertOk()->assertJsonPath('data.tier', 'free');
});

it('does not bring back a refunded subscription when the app verifies the same transaction', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    keepStateVerify($this, 'iap-verify:keep-orig-0000001')->assertOk();
    IapSubscription::query()->sole()->forceFill(['status' => 'refunded'])->save();

    keepStateVerify($this, 'iap-verify:keep-orig-0000001:again')
        ->assertStatus(409)
        ->assertJsonPath('error.conflict.kind', 'stale_receipt');

    expect(IapSubscription::query()->sole()->status)->toBe('refunded');
});

it('does not bring back a refunded subscription when the transaction carries the revocation', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    keepStateVerify($this, 'iap-verify:keep-orig-0000001')->assertOk();
    IapSubscription::query()->sole()->forceFill(['status' => 'refunded'])->save();

    keepStateVerify($this, 'iap-verify:keep-orig-0000001:revoked', [
        'transactionId'  => 'keep-tx-00000009',
        'purchaseDate'   => now()->subMinute()->getTimestampMs(),
        'revocationDate' => now()->subSecond()->getTimestampMs(),
    ])->assertStatus(409);

    expect(IapSubscription::query()->sole()->status)->toBe('refunded');
});

it('changes nothing when the app verifies a transaction we already have', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    keepStateVerify($this, 'iap-verify:keep-orig-0000001')->assertOk();
    $sub = IapSubscription::query()->sole();
    // An upgrade notification moved the plan and the period on since.
    $sub->forceFill(['plan' => 'pro_annual', 'current_period_ends_at' => now()->addMonth()->addDay()])->save();
    $events = IapSubscriptionEvent::query()->count();

    keepStateVerify($this, 'iap-verify:keep-orig-0000001:again', [
        'expiresDate' => now()->addMonths(3)->getTimestampMs(),
    ])->assertStatus(200);

    $sub->refresh();
    expect($sub->plan)->toBe('pro_annual')
        ->and($sub->current_period_ends_at?->isBefore(now()->addMonths(2)))->toBeTrue()
        ->and(IapSubscriptionEvent::query()->count())->toBe($events);
});

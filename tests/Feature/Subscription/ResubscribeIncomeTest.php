<?php

declare(strict_types=1);

use App\Domain\Subscription\Iap\IapSubscriptionService;
use App\Domain\Subscription\Jobs\ProjectRevenueOutbox;
use App\Domain\Subscription\Models\IapSubscription;
use App\Domain\Subscription\Models\RevenueEvent;
use App\Domain\Subscription\Models\RevenueOutboxEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/*
 * A paid resubscribe and an Apple upgrade are income, counted once per
 * Apple transaction whether verify or a store notification sees it first.
 * Turning auto-renew back on moves no money and records nothing.
 */

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    config([
        'subscription.iap.apple.bundle_id' => 'app.zelta',
        'subscription.iap.receipt_pepper'  => 'test-pepper',
    ]);
});

function endedAppleRow(User $user): IapSubscription
{
    return IapSubscription::query()->create([
        'id'                       => (string) Str::uuid(),
        'user_id'                  => $user->id,
        'store'                    => 'apple',
        'tier'                     => 'pro',
        'plan'                     => 'pro_monthly',
        'status'                   => 'expired',
        'original_transaction_id'  => 'income-orig-00001',
        'current_period_starts_at' => now()->subMonths(2),
        'current_period_ends_at'   => now()->subMonth(),
    ]);
}

/**
 * @return array<string, mixed>
 */
function resubscribeTx(string $transactionId, string $productId = 'zelta_pro_monthly'): array
{
    return [
        'originalTransactionId' => 'income-orig-00001',
        'transactionId'         => $transactionId,
        'productId'             => $productId,
        'currency'              => 'EUR',
        'price'                 => 5990,
        'purchaseDate'          => now()->subMinute()->getTimestampMs(),
        'expiresDate'           => now()->addMonth()->getTimestampMs(),
    ];
}

/**
 * @param array<string, mixed> $tx
 */
function resubscribeJws(array $tx): string
{
    $enc = static fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');

    return $enc((string) json_encode(['alg' => 'ES256'])) . '.'
        . $enc((string) json_encode(array_merge($tx, ['bundleId' => 'app.zelta', 'environment' => 'Sandbox']))) . '.'
        . $enc('sig');
}

/**
 * @param array<string, mixed> $tx
 * @return array<string, mixed>
 */
function appleNotice(string $type, ?string $subtype, array $tx): array
{
    return [
        'notificationType' => $type,
        'subtype'          => $subtype,
        'notificationUUID' => (string) Str::uuid(),
        'data'             => ['transactionInfo' => $tx],
    ];
}

function incomeFor(string $transactionId): int
{
    (new ProjectRevenueOutbox())->handle();

    return RevenueEvent::query()
        ->where('source_event_id', IapSubscriptionService::appleTransactionEventId($transactionId))
        ->where('event_type', RevenueEvent::TYPE_SUBSCRIPTION_INITIAL)
        ->count();
}

it('records a paid resubscribe seen by verify as income', function (): void {
    $user = User::factory()->create();
    endedAppleRow($user);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->postJson('/api/v1/subscription/iap/verify', [
        'platform'                => 'apple_iap',
        'receipt'                 => resubscribeJws(resubscribeTx('income-tx-000002')),
        'original_transaction_id' => 'income-orig-00001',
    ], ['Idempotency-Key' => 'iap-verify:income-orig-00001'])
        ->assertOk()
        ->assertJsonPath('meta.reactivated', true);

    expect(incomeFor('income-tx-000002'))->toBe(1);
});

it('counts a resubscribe once when verify and the notification both see it', function (): void {
    $user = User::factory()->create();
    endedAppleRow($user);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $tx = resubscribeTx('income-tx-000003');

    $this->postJson('/api/v1/subscription/iap/verify', [
        'platform'                => 'apple_iap',
        'receipt'                 => resubscribeJws($tx),
        'original_transaction_id' => 'income-orig-00001',
    ], ['Idempotency-Key' => 'iap-verify:income-orig-00001'])->assertOk();
    (new ProjectRevenueOutbox())->handle();

    $this->postJson('/api/webhooks/apple/notifications', appleNotice('SUBSCRIBED', 'RESUBSCRIBE', $tx))->assertOk();

    expect(incomeFor('income-tx-000003'))->toBe(1)
        ->and(RevenueEvent::query()->count())->toBe(1)
        ->and(RevenueOutboxEvent::query()->sole()->status)->toBe(RevenueOutboxEvent::STATUS_DELIVERED);
});

it('counts a resubscribe once when the notification comes before verify', function (): void {
    $user = User::factory()->create();
    endedAppleRow($user);
    $tx = resubscribeTx('income-tx-000004');

    $this->postJson('/api/webhooks/apple/notifications', appleNotice('SUBSCRIBED', 'RESUBSCRIBE', $tx))->assertOk();

    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $this->postJson('/api/v1/subscription/iap/verify', [
        'platform'                => 'apple_iap',
        'receipt'                 => resubscribeJws($tx),
        'original_transaction_id' => 'income-orig-00001',
    ], ['Idempotency-Key' => 'iap-verify:income-orig-00001'])->assertOk();

    expect(incomeFor('income-tx-000004'))->toBe(1)
        ->and(RevenueEvent::query()->count())->toBe(1);
});

it('records an Apple upgrade with a price as income, once per transaction', function (): void {
    $user = User::factory()->create();
    $sub = endedAppleRow($user);
    $sub->forceFill(['status' => 'active', 'current_period_ends_at' => now()->addWeek()])->save();
    $tx = resubscribeTx('income-tx-000005', 'zelta_pro_annual');
    $tx['expiresDate'] = now()->addYear()->getTimestampMs();

    $this->postJson('/api/webhooks/apple/notifications', appleNotice('DID_CHANGE_RENEWAL_PREF', 'UPGRADE', $tx))->assertOk();
    // Apple sends the notification again.
    $this->postJson('/api/webhooks/apple/notifications', appleNotice('DID_CHANGE_RENEWAL_PREF', 'UPGRADE', $tx))->assertOk();

    expect(incomeFor('income-tx-000005'))->toBe(1)
        ->and(RevenueEvent::query()->count())->toBe(1);
});

it('records nothing when auto-renew is turned back on', function (): void {
    $user = User::factory()->create();
    $sub = endedAppleRow($user);
    $sub->forceFill(['status' => 'active', 'cancel_at_period_end' => true, 'current_period_ends_at' => now()->addWeek()])->save();

    $this->postJson('/api/webhooks/apple/notifications', appleNotice('DID_CHANGE_RENEWAL_STATUS', 'AUTO_RENEW_ENABLED', resubscribeTx('income-tx-000006')))
        ->assertOk();

    expect(RevenueOutboxEvent::query()->count())->toBe(0)
        ->and($sub->refresh()->cancel_at_period_end)->toBeFalse();
});

it('never puts a delivered income row back to pending', function (): void {
    $service = app(IapSubscriptionService::class);
    $payload = ['userId' => User::factory()->create()->id, 'amount' => 5990, 'decimals' => 3, 'denomination' => 'EUR'];
    $row = $service->enqueueRevenueOutbox('apple', 'apple:tx:delivered-1', 'iap_subscription_initial', $payload);
    $row->forceFill(['status' => RevenueOutboxEvent::STATUS_DELIVERED])->save();

    $service->enqueueRevenueOutbox('apple', 'apple:tx:delivered-1', 'iap_subscription_initial', $payload);

    expect($row->refresh()->status)->toBe(RevenueOutboxEvent::STATUS_DELIVERED);
});

it('gives Pro after a resubscribe notification alone, with the new period end', function (): void {
    $user = User::factory()->create();
    $sub = endedAppleRow($user);

    $this->postJson('/api/webhooks/apple/notifications', appleNotice('SUBSCRIBED', 'RESUBSCRIBE', resubscribeTx('income-tx-000007')))
        ->assertOk();

    expect($sub->refresh()->givesPro())->toBeTrue()
        ->and($sub->current_period_ends_at?->isAfter(now()->addWeeks(3)))->toBeTrue();
});

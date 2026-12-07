<?php

declare(strict_types=1);

use App\Domain\Subscription\Models\IapReceipt;
use App\Domain\Subscription\Models\IapSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeGooglePlay;

/*
 * The person changes plan A -> B -> C in Google Play, and the app verifies
 * only C, which links to B. No stored token matches, but it is still the
 * same subscription.
 */

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    config([
        'subscription.iap.google.package_name'     => 'app.zelta',
        'subscription.iap.google.webhook_audience' => '',
        'subscription.iap.receipt_pepper'          => 'test-pepper',
    ]);
});

function skippedTokenRow(User $user, string $token): IapSubscription
{
    $sub = IapSubscription::query()->create([
        'id'                            => (string) Str::uuid(),
        'user_id'                       => $user->id,
        'store'                         => 'google',
        'tier'                          => 'pro',
        'plan'                          => 'pro_monthly',
        'status'                        => 'active',
        'play_subscription_resource_id' => hash('sha256', $token),
        'google_purchase_token_hash'    => hash_hmac('sha256', $token, 'test-pepper'),
        'google_obfuscated_account_id'  => hash('sha256', (string) $user->uuid),
        'current_period_ends_at'        => now()->addWeek(),
    ]);
    IapReceipt::query()->create([
        'user_id'              => $user->id,
        'iap_subscription_id'  => $sub->id,
        'store'                => 'google',
        'product_id'           => 'zelta_pro',
        'tier'                 => 'pro',
        'environment'          => 'production',
        'amount_smallest_unit' => 4_990_000,
        'amount_decimals'      => 6,
        'amount_currency'      => 'USD',
    ]);

    return $sub;
}

/**
 * @return array<string, mixed>
 */
function tokenCForUser(User $user): array
{
    return FakeGooglePlay::v2('annual', [
        'linkedPurchaseToken'        => 'token-b',
        'externalAccountIdentifiers' => ['obfuscatedExternalAccountId' => hash('sha256', (string) $user->uuid)],
    ], 'zelta_pro', now()->addYear()->toIso8601String());
}

it('keeps the subscription when the app verifies a token two plan changes on', function (): void {
    $user = User::factory()->create();
    $sub = skippedTokenRow($user, 'token-a');
    FakeGooglePlay::answer(['token-c' => tokenCForUser($user)]);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->postJson('/api/v1/subscription/iap/verify', [
        'platform' => 'google_play',
        'receipt'  => 'token-c',
    ], ['Idempotency-Key' => 'iap-verify:GPA.0000-skipped'])
        ->assertOk()
        ->assertJsonPath('data.id', $sub->id)
        ->assertJsonPath('data.plan', 'pro_annual');

    expect(IapSubscription::query()->count())->toBe(1)
        ->and($sub->refresh()->google_purchase_token_hash)->toBe(hash_hmac('sha256', 'token-c', 'test-pepper'));
});

it('never takes another user\'s subscription for a skipped token', function (): void {
    $owner = User::factory()->create();
    $theirs = skippedTokenRow($owner, 'token-a');
    $user = User::factory()->create();
    FakeGooglePlay::answer(['token-c' => tokenCForUser($user)]);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->postJson('/api/v1/subscription/iap/verify', [
        'platform' => 'google_play',
        'receipt'  => 'token-c',
    ], ['Idempotency-Key' => 'iap-verify:GPA.0000-skipped-2'])->assertOk();

    expect($theirs->refresh()->google_purchase_token_hash)->toBe(hash_hmac('sha256', 'token-a', 'test-pepper'))
        ->and(IapSubscription::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('does not take a subscription bound to another store account for a skipped token', function (): void {
    $user = User::factory()->create();
    $sub = skippedTokenRow($user, 'token-a');
    $sub->forceFill(['google_obfuscated_account_id' => hash('sha256', 'someone-else')])->save();
    FakeGooglePlay::answer(['token-c' => tokenCForUser($user)]);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->postJson('/api/v1/subscription/iap/verify', [
        'platform' => 'google_play',
        'receipt'  => 'token-c',
    ], ['Idempotency-Key' => 'iap-verify:GPA.0000-skipped-3']);

    expect($sub->refresh()->google_purchase_token_hash)->toBe(hash_hmac('sha256', 'token-a', 'test-pepper'));
});

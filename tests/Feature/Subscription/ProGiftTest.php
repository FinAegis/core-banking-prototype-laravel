<?php

/**
 * Zelta Pro given by an operator: the app reads it as plan pro_gift from
 * source gift_code, a paid subscription wins over it, and it never blocks a
 * purchase or uses up the free trial.
 */

declare(strict_types=1);

use App\Domain\Compliance\Models\AuditLog;
use App\Domain\Subscription\Models\IapSubscription;
use App\Domain\Subscription\Models\ProGift;
use App\Domain\Subscription\Projections\SubscriptionProjection;
use App\Domain\Subscription\Services\ProGifts;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    $this->operator = User::factory()->withAdminRole()->create();
});

it('gives Pro for three months in the shape the app reads', function (): void {
    $this->travelTo('2026-12-08 20:00:00');
    $user = User::factory()->create();

    $gift = app(ProGifts::class)->give($user, 3, $this->operator, 'Investor demo', 'console');

    expect($gift)->toBeInstanceOf(ProGift::class)
        ->and($gift->ends_at->toIso8601String())->toBe('2027-03-08T20:00:00+00:00');

    $projection = app(SubscriptionProjection::class);
    expect($projection->for($user))->toMatchArray([
        'tier'             => 'pro',
        'source'           => 'gift_code',
        'plan'             => 'pro_gift',
        'currentPeriodEnd' => '2027-03-08T20:00:00+00:00',
    ])
        ->and($projection->record($user))->toBe([
            'id'                      => $gift->id,
            'plan'                    => 'pro_gift',
            'status'                  => 'active',
            'source'                  => 'gift_code',
            'current_period_ends_at'  => '2027-03-08T20:00:00+00:00',
            'cancelled_at_period_end' => true,
            'paused_until'            => null,
            'grace_end_date'          => null,
            'trial_ends_at'           => null,
        ])
        ->and($projection->entitlements($user))->toMatchArray([
            'tier'           => 'pro',
            'features'       => ['analytics_export' => true, 'priority_support' => true],
            'trial_eligible' => true,
            'expires_at'     => '2027-03-08T20:00:00+00:00',
            'period'         => null,
            'auto_renew'     => false,
        ]);

    $audit = AuditLog::query()->where('action', ProGifts::AUDIT_GIVEN)->sole();
    expect($audit->metadata)->toMatchArray(['operator_user_id' => $this->operator->id, 'via' => 'console']);
});

it('answers the gift on the app endpoints', function (): void {
    $user = User::factory()->create();
    app(ProGifts::class)->give($user, 3, $this->operator, null, 'console');
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->getJson('/api/v1/subscription/me')
        ->assertOk()
        ->assertJsonPath('data.plan', 'pro_gift')
        ->assertJsonPath('data.source', 'gift_code')
        ->assertJsonPath('data.status', 'active');

    $this->getJson('/api/v1/me/entitlements')
        ->assertOk()
        ->assertJsonPath('data.tier', 'pro');
});

it('gives the free plan again once the gift ends or is revoked', function (): void {
    $user = User::factory()->create();
    app(ProGifts::class)->give($user, 1, $this->operator, null, 'console');
    $projection = app(SubscriptionProjection::class);

    $this->travel(32)->days();
    expect($projection->for($user)['tier'])->toBe('free')
        ->and($projection->record($user))->toBeNull();

    $other = User::factory()->create();
    app(ProGifts::class)->give($other, 3, $this->operator, null, 'console');
    expect(app(ProGifts::class)->revoke($other, $this->operator, 'admin'))->toBeTrue()
        ->and($projection->for($other)['tier'])->toBe('free')
        ->and($projection->record($other))->toBeNull()
        ->and(app(ProGifts::class)->revoke($other, $this->operator, 'admin'))->toBeFalse()
        ->and(AuditLog::query()->where('action', ProGifts::AUDIT_REVOKED)->count())->toBe(1);
});

it('does not give a second gift while one is running', function (): void {
    $user = User::factory()->create();
    app(ProGifts::class)->give($user, 3, $this->operator, null, 'console');

    expect(app(ProGifts::class)->give($user, 3, $this->operator, null, 'console'))->toBeNull()
        ->and(ProGift::query()->count())->toBe(1);
});

it('refuses a gift of no months or of more than two years', function (int $months): void {
    app(ProGifts::class)->give(User::factory()->create(), $months, $this->operator, null, 'console');
})->with(['none' => [0], 'over two years' => [25]])->throws(InvalidArgumentException::class);

it('lets a store subscription win over a gift and never blocks a purchase', function (): void {
    $user = User::factory()->create();
    app(ProGifts::class)->give($user, 3, $this->operator, null, 'console');
    $projection = app(SubscriptionProjection::class);

    expect($projection->hasActiveProSubscription($user, 'iap'))->toBeFalse()
        ->and($projection->hasActiveProSubscription($user, 'stripe'))->toBeFalse();

    IapSubscription::query()->create([
        'id'                     => (string) Str::uuid(),
        'user_id'                => $user->id,
        'store'                  => 'apple',
        'tier'                   => 'pro',
        'plan'                   => 'pro_monthly',
        'status'                 => 'active',
        'current_period_ends_at' => now()->addMonth(),
        'cancel_at_period_end'   => false,
    ]);

    expect($projection->for($user)['source'])->toBe('apple_iap')
        ->and($projection->record($user))->toMatchArray(['plan' => 'pro_monthly', 'source' => 'apple_iap']);
});

<?php

declare(strict_types=1);

use App\Domain\AccountProvisioning\Models\AccountFlag;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config([
        'mobile.feature_states.identity_verification' => '',
        'mobile.feature_states.bank_transfers'        => '',
        'mobile.feature_states.zelta_pro'             => '',
        'mobile.feature_preview_user_ids'             => [],
        'pricing.price_list.starts_at'                => null,
    ]);
});

it('requires authentication', function (): void {
    $this->getJson('/api/v1/mobile/features')->assertUnauthorized();
});

it('hides both features by default', function (): void {
    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);

    $this->getJson('/api/v1/mobile/features')
        ->assertOk()
        ->assertExactJson(['data' => [
            'identity_verification' => 'hidden',
            'bank_transfers'        => 'hidden',
            'zelta_pro'             => 'hidden',
        ]]);
});

it('answers live only for a feature the switch marks live', function (): void {
    config(['mobile.feature_states.bank_transfers' => 'LIVE ']);
    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);

    $this->getJson('/api/v1/mobile/features')
        ->assertOk()
        ->assertExactJson(['data' => [
            'identity_verification' => 'hidden',
            'bank_transfers'        => 'live',
            'zelta_pro'             => 'hidden',
        ]]);
});

it('does not treat present provider credentials as live', function (): void {
    config([
        'services.ondato.application_id' => 'app-id',
        'services.ondato.secret'         => 'secret',
        'services.bridge.api_key'        => 'key',
    ]);
    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);

    $this->getJson('/api/v1/mobile/features')
        ->assertOk()
        ->assertJsonPath('data.identity_verification', 'hidden')
        ->assertJsonPath('data.bank_transfers', 'hidden');
});

it('answers preview to a user on the preview list', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    config(['mobile.feature_preview_user_ids' => [(string) $user->id]]);

    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $this->getJson('/api/v1/mobile/features')
        ->assertOk()
        ->assertExactJson(['data' => [
            'identity_verification' => 'preview',
            'bank_transfers'        => 'preview',
            'zelta_pro'             => 'preview',
        ]]);

    Sanctum::actingAs($other, ['read', 'write', 'delete']);
    $this->getJson('/api/v1/mobile/features')
        ->assertOk()
        ->assertJsonPath('data.identity_verification', 'hidden')
        ->assertJsonPath('data.bank_transfers', 'hidden');
});

it('keeps live ahead of preview', function (): void {
    $user = User::factory()->create();
    config([
        'mobile.feature_states.identity_verification' => 'live',
        'mobile.feature_preview_user_ids'             => [(string) $user->id],
    ]);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->getJson('/api/v1/mobile/features')
        ->assertOk()
        ->assertJsonPath('data.identity_verification', 'live')
        ->assertJsonPath('data.bank_transfers', 'preview');
});

it('never shows a preview to an app review account, even when it is listed', function (): void {
    $reviewer = User::factory()->create();
    AccountFlag::query()->create([
        'user_id'           => $reviewer->id,
        'is_review_account' => true,
        'expires_at'        => now()->addDays(30),
    ]);
    config(['mobile.feature_preview_user_ids' => [(string) $reviewer->id]]);
    Sanctum::actingAs($reviewer, ['read', 'write', 'delete']);

    $this->getJson('/api/v1/mobile/features')
        ->assertOk()
        ->assertExactJson(['data' => [
            'identity_verification' => 'hidden',
            'bank_transfers'        => 'hidden',
            'zelta_pro'             => 'hidden',
        ]]);
});

it('reads the preview list from a comma separated environment value', function (): void {
    $name = 'MOBILE_FEATURE_PREVIEW_USER_IDS';
    putenv("{$name}= 1, 9,,9 ");
    $_ENV[$name] = $_SERVER[$name] = ' 1, 9,,9 ';
    try {
        /** @var array<string, mixed> $config */
        $config = require base_path('config/mobile.php');
    } finally {
        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
    }

    expect($config['feature_preview_user_ids'])->toBe(['1', '9']);
});

it('hides Zelta Pro by default', function (): void {
    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);

    $this->getJson('/api/v1/mobile/features')
        ->assertOk()
        ->assertJsonPath('data.zelta_pro', 'hidden');
});

it('keeps Zelta Pro hidden when switched on with no start date or no notice', function (?string $startsAt): void {
    // The Terms describe Zelta Pro (4.5) only from a valid notice day, so it
    // is never sold without them.
    config([
        'mobile.feature_states.zelta_pro' => 'live',
        'pricing.price_list.starts_at'    => $startsAt,
        'pricing.price_list.notice_at'    => null,
    ]);
    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);

    $this->getJson('/api/v1/mobile/features')
        ->assertOk()
        ->assertJsonPath('data.zelta_pro', 'hidden')
        ->assertJsonPath('data.bank_transfers', 'hidden');
})->with(['no start date' => [null], 'a passed start without notice' => ['2026-01-01T00:00:00Z']]);

it('keeps Zelta Pro hidden until the start date, then live', function (): void {
    $this->travelTo(Illuminate\Support\Carbon::parse('2027-01-15T12:00:00Z'));
    config([
        'mobile.feature_states.zelta_pro' => 'live',
        'pricing.price_list.starts_at'    => '2027-02-01T00:00:00Z',
        'pricing.price_list.notice_at'    => '2026-12-31T00:00:00Z',
    ]);
    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);

    $this->getJson('/api/v1/mobile/features')
        ->assertOk()
        ->assertJsonPath('data.zelta_pro', 'hidden');

    $this->travelTo(Illuminate\Support\Carbon::parse('2027-02-01T00:00:00Z'));

    $this->getJson('/api/v1/mobile/features')
        ->assertOk()
        ->assertJsonPath('data.zelta_pro', 'live');
});

it('keeps Zelta Pro hidden when the start date is not a date', function (): void {
    config([
        'mobile.feature_states.zelta_pro' => 'live',
        'pricing.price_list.starts_at'    => 'next spring',
    ]);
    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);

    $this->getJson('/api/v1/mobile/features')
        ->assertOk()
        ->assertJsonPath('data.zelta_pro', 'hidden');
});

it('shows Zelta Pro as preview to a preview user before the start date', function (): void {
    $this->travelTo(Illuminate\Support\Carbon::parse('2027-01-15T12:00:00Z'));
    $user = User::factory()->create();
    config([
        'mobile.feature_states.zelta_pro' => 'live',
        'pricing.price_list.starts_at'    => '2027-02-01T00:00:00Z',
        'mobile.feature_preview_user_ids' => [(string) $user->id],
    ]);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->getJson('/api/v1/mobile/features')
        ->assertOk()
        ->assertJsonPath('data.zelta_pro', 'preview');
});

it('answers zelta_pro live only for a user with early prices, before the start date', function (): void {
    config(['pricing.price_list.starts_at' => now()->addMonth()->toIso8601String()]);
    $early = User::factory()->create();
    app(App\Domain\AccountProvisioning\Services\FeatureGrants::class)
        ->grant($early, App\Domain\AccountProvisioning\Enums\GrantedFeature::EarlyPrices, User::factory()->withAdminRole()->create(), null, 'console');

    Sanctum::actingAs($early, ['read', 'write', 'delete']);
    $this->getJson('/api/v1/mobile/features')
        ->assertOk()
        ->assertExactJson(['data' => [
            'identity_verification' => 'hidden',
            'bank_transfers'        => 'hidden',
            'zelta_pro'             => 'live',
        ]]);

    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);
    $this->getJson('/api/v1/mobile/features')->assertOk()->assertJsonPath('data.zelta_pro', 'hidden');
});

it('never answers zelta_pro live early for an app review account', function (): void {
    $reviewer = User::factory()->create();
    app(App\Domain\AccountProvisioning\Services\FeatureGrants::class)
        ->grant($reviewer, App\Domain\AccountProvisioning\Enums\GrantedFeature::EarlyPrices, User::factory()->withAdminRole()->create(), null, 'console');
    AccountFlag::query()->create([
        'user_id'           => $reviewer->id,
        'is_review_account' => true,
        'expires_at'        => now()->addDays(30),
    ]);

    Sanctum::actingAs($reviewer, ['read', 'write', 'delete']);
    $this->getJson('/api/v1/mobile/features')->assertOk()->assertJsonPath('data.zelta_pro', 'hidden');
});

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
        'mobile.feature_preview_user_ids'             => [],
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

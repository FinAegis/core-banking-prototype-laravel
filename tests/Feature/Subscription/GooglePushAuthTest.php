<?php

declare(strict_types=1);

use App\Domain\Subscription\Models\ProcessedWebhookEvent;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

const PUSH_EMAIL = 'zelta-play-push@zelta-app.iam.gserviceaccount.com';

beforeEach(function (): void {
    config(['cache.default' => 'array']);

    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    assert($key !== false);
    openssl_pkey_export($key, $pem);
    $details = openssl_pkey_get_details($key);
    assert(is_array($details));
    $b64url = static fn (string $bin): string => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');

    $this->privateKey = $pem;
    Http::fake([
        'https://www.googleapis.com/oauth2/v3/certs' => Http::response(['keys' => [[
            'kty' => 'RSA',
            'alg' => 'RS256',
            'use' => 'sig',
            'kid' => 'test-kid',
            'n'   => $b64url($details['rsa']['n']),
            'e'   => $b64url($details['rsa']['e']),
        ]]]),
    ]);

    config([
        'subscription.iap.google.package_name'         => 'com.zelta.wallet',
        'subscription.iap.google.webhook_audience'     => 'https://zelta.app',
        'subscription.iap.google.webhook_push_email'   => PUSH_EMAIL,
        'subscription.iap.google.service_account_path' => null,
        'subscription.iap.google.service_account_json' => null,
        'subscription.iap.receipt_pepper'              => 'test-pepper',
    ]);
});

/**
 * @param array<string, mixed> $overrides
 */
function pushToken(string $privateKey, array $overrides = []): string
{
    $claims = array_merge([
        'iss'            => 'https://accounts.google.com',
        'aud'            => 'https://zelta.app',
        'email'          => PUSH_EMAIL,
        'email_verified' => true,
        'iat'            => time(),
        'exp'            => time() + 3600,
    ], $overrides);

    return JWT::encode($claims, $privateKey, 'RS256', 'test-kid');
}

/**
 * @return array<string, mixed>
 */
function pushBody(): array
{
    return [
        'message' => [
            'data'      => base64_encode((string) json_encode(['testNotification' => ['version' => '1.0']])),
            'messageId' => (string) Str::uuid(),
        ],
        'subscription' => 'projects/zelta-app/subscriptions/play-rtdn-push',
    ];
}

it('accepts a push signed for the configured push service account', function () {
    $this->withHeader('Authorization', 'Bearer ' . pushToken($this->privateKey))
        ->postJson('/api/webhooks/google/play', pushBody())
        ->assertOk()
        ->assertJsonMissing(['reason' => 'invalid_jwt']);

    expect(ProcessedWebhookEvent::query()->where('provider', 'google')->count())->toBe(1);
});

it('refuses a push whose token belongs to another service account', function () {
    $token = pushToken($this->privateKey, ['email' => 'attacker@other-project.iam.gserviceaccount.com']);

    $this->withHeader('Authorization', 'Bearer ' . $token)
        ->postJson('/api/webhooks/google/play', pushBody())
        ->assertOk()
        ->assertJson(['reason' => 'invalid_jwt']);

    expect(ProcessedWebhookEvent::query()->count())->toBe(0);
});

it('refuses a push whose email is not verified', function () {
    $token = pushToken($this->privateKey, ['email_verified' => false]);

    $this->withHeader('Authorization', 'Bearer ' . $token)
        ->postJson('/api/webhooks/google/play', pushBody())
        ->assertJson(['reason' => 'invalid_jwt']);
});

it('refuses a push from another issuer', function () {
    $token = pushToken($this->privateKey, ['iss' => 'https://evil.example']);

    $this->withHeader('Authorization', 'Bearer ' . $token)
        ->postJson('/api/webhooks/google/play', pushBody())
        ->assertJson(['reason' => 'invalid_jwt']);
});

it('refuses every push while no push service account is configured', function () {
    config(['subscription.iap.google.webhook_push_email' => '']);

    $this->withHeader('Authorization', 'Bearer ' . pushToken($this->privateKey))
        ->postJson('/api/webhooks/google/play', pushBody())
        ->assertJson(['reason' => 'invalid_jwt']);

    expect(ProcessedWebhookEvent::query()->count())->toBe(0);
});

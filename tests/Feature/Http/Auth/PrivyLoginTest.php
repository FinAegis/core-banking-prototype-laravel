<?php

declare(strict_types=1);

use App\Domain\Auth\Services\ErasedPrivyIdentities;
use App\Domain\Auth\Services\PrivyJwtVerifier;
use App\Models\User;
use Firebase\JWT\JWT;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Support\Facades\Cache;
use Mockery\MockInterface;

/**
 * @return array{privatePem: string, jwk: array<string, string>, kid: string}
 */
function privy_login_test_keypair(): array
{
    $resource = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);

    if ($resource === false) {
        throw new RuntimeException('Failed to generate RSA keypair: ' . openssl_error_string());
    }

    $privatePem = '';
    openssl_pkey_export($resource, $privatePem);
    $details = openssl_pkey_get_details($resource);
    if ($details === false) {
        throw new RuntimeException('Failed to read RSA key details');
    }

    $kid = 'privy-feature-test';

    $base64Url = static fn (string $bin): string => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');

    $jwk = [
        'kty' => 'RSA',
        'use' => 'sig',
        'alg' => 'RS256',
        'kid' => $kid,
        'n'   => $base64Url($details['rsa']['n']),
        'e'   => $base64Url($details['rsa']['e']),
    ];

    return ['privatePem' => $privatePem, 'jwk' => $jwk, 'kid' => $kid];
}

/**
 * @param array<string, mixed> $payload
 */
function privy_login_make_token(array $payload, string $privatePem, string $kid): string
{
    return JWT::encode($payload, $privatePem, 'RS256', $kid);
}

beforeEach(function (): void {
    config([
        'privy.app_id'                 => 'mobile-app-id',
        'privy.app_secret'             => 'mobile-secret',
        'privy.jwks_url'               => 'https://privy.example/.well-known/jwks.json',
        'privy.issuer'                 => 'privy.io',
        'privy.jwks_cache_ttl_seconds' => 3600,
        'cache.default'                => 'array',
    ]);

    Cache::store('array')->flush();

    $this->keypair = privy_login_test_keypair();

    /** @var ClientInterface&MockInterface $httpClient */
    $httpClient = Mockery::mock(ClientInterface::class);
    $jwksResponse = new PsrResponse(200, [], (string) json_encode(['keys' => [$this->keypair['jwk']]]));

    // Per-test overrides go into this map — keyed by URL prefix. Anything
    // not in the map and not the JWKS URL returns 404. Tests that need a
    // specific Privy users-API response set $this->usersApiResponses[<url>].
    $this->usersApiResponses = [];

    /** @var Mockery\Expectation $expectation */
    $expectation = $httpClient->shouldReceive('request');
    $expectation->andReturnUsing(function (string $method, string $url) use ($jwksResponse) {
        if ($url === 'https://privy.example/.well-known/jwks.json') {
            return $jwksResponse;
        }
        foreach ($this->usersApiResponses as $prefix => $response) {
            if (str_starts_with($url, (string) $prefix)) {
                return $response;
            }
        }

        return new PsrResponse(404, [], '{}');
    });

    $this->httpClient = $httpClient;

    // Bind a verifier that uses the mocked HTTP client into the container so
    // controller-resolved instances pick it up.
    $this->app->bind(PrivyJwtVerifier::class, fn () => new PrivyJwtVerifier($httpClient));
});

/**
 * @param array<string, mixed> $extraClaims
 */
function privy_login_jwt(array $extraClaims, object $context): string
{
    return privy_login_make_token([
        'sub' => 'did:privy:default0123456789',
        'iss' => 'privy.io',
        'aud' => 'mobile-app-id',
        'iat' => time() - 60,
        'exp' => time() + 3600,
        ...$extraClaims,
    ], $context->keypair['privatePem'], $context->keypair['kid']);
}

it('creates a new user with the linked email from the JWT', function (): void {
    $token = privy_login_jwt([
        'sub'             => 'did:privy:newuser0123456789',
        'linked_accounts' => [
            ['type' => 'email', 'address' => 'Jane@Example.com', 'verified_at' => time() - 100],
        ],
    ], $this);

    $response = $this->postJson('/api/v1/auth/privy-login', [
        'privy_token' => $token,
        'name'        => 'Jane Doe',
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.is_new_user', true)
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.user.email', 'jane@example.com');

    $user = User::where('privy_user_id', 'did:privy:newuser0123456789')->firstOrFail();
    expect($user->email)->toBe('jane@example.com')
        ->and($user->name)->toBe('Jane Doe')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->privy_linked_at)->not->toBeNull()
        ->and($user->tokens()->count())->toBe(1);
});

it('records the time of a Privy app sign-in', function (): void {
    $user = User::factory()->create(['privy_user_id' => 'did:privy:returning0123456789', 'email' => 'back@example.com']);
    $token = privy_login_jwt([
        'sub'             => 'did:privy:returning0123456789',
        'linked_accounts' => [['type' => 'email', 'address' => 'back@example.com', 'verified_at' => time() - 100]],
    ], $this);

    $this->postJson('/api/v1/auth/privy-login', ['privy_token' => $token])->assertOk();

    expect($user->fresh()?->last_login_at)->not->toBeNull();
});

it('signs in a returning user while password sign-in is off', function (): void {
    config(['auth.password_login_enabled' => false]);
    $user = User::factory()->create(['privy_user_id' => 'did:privy:nopassword0123456', 'email' => 'nopass@example.com']);
    $token = privy_login_jwt([
        'sub'             => 'did:privy:nopassword0123456',
        'linked_accounts' => [['type' => 'email', 'address' => 'nopass@example.com', 'verified_at' => time() - 100]],
    ], $this);

    $this->postJson('/api/v1/auth/privy-login', ['privy_token' => $token])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.user.email', 'nopass@example.com');

    expect($user->tokens()->count())->toBe(1);
});

it('provisions a personal team for a brand-new Privy mobile signup', function (): void {
    $token = privy_login_jwt([
        'sub'             => 'did:privy:mobileteam',
        'linked_accounts' => [['type' => 'email', 'address' => 'mobileteam@example.com']],
    ], $this);

    $this->postJson('/api/v1/auth/privy-login', ['privy_token' => $token])->assertOk();

    // Cross-client account merging means this mobile-created user can later
    // sign in on the web — a teamless user 500s on every team-aware view.
    // personalTeam() is defined as ownedTeams->where('personal_team', true)
    // ->first() — a non-null result proves a personal team was provisioned.
    $user = User::where('privy_user_id', 'did:privy:mobileteam')->firstOrFail();
    expect($user->personalTeam())->not->toBeNull();
    expect($user->currentTeam)->not->toBeNull();
});

it('heals a returning Privy user that has no personal team', function (): void {
    // Mobile users created before team provisioning existed are teamless;
    // cross-client merging means they can later sign in on the web and 500.
    User::factory()->create([
        'email'           => 'mobileheal@example.com',
        'privy_user_id'   => 'did:privy:mobileheal',
        'privy_linked_at' => now(),
    ]);

    $token = privy_login_jwt([
        'sub'             => 'did:privy:mobileheal',
        'linked_accounts' => [['type' => 'email', 'address' => 'mobileheal@example.com']],
    ], $this);

    $this->postJson('/api/v1/auth/privy-login', ['privy_token' => $token])
        ->assertOk()
        ->assertJsonPath('data.is_new_user', false);

    $user = User::where('privy_user_id', 'did:privy:mobileheal')->firstOrFail();
    expect($user->personalTeam())->not->toBeNull();
});

it('falls back to the Privy users API when the JWT has no linked email', function (): void {
    $this->usersApiResponses['https://auth.privy.io/api/v1/users/did%3Aprivy%3Anolinkedclaim'] =
        new PsrResponse(200, [], (string) json_encode([
            'id'              => 'did:privy:nolinkedclaim',
            'linked_accounts' => [
                ['type' => 'wallet', 'address' => '0xabc'],
                ['type' => 'email', 'address' => 'fallback@example.com'],
            ],
        ]));

    $token = privy_login_jwt([
        'sub' => 'did:privy:nolinkedclaim',
    ], $this);

    $response = $this->postJson('/api/v1/auth/privy-login', ['privy_token' => $token]);

    $response->assertOk()
        ->assertJsonPath('data.user.email', 'fallback@example.com')
        ->assertJsonPath('data.is_new_user', true);
});

it('returns 422 NO_EMAIL_LINKED when neither the JWT nor Privy API yield an email', function (): void {
    $this->usersApiResponses['https://auth.privy.io/api/v1/users/'] =
        new PsrResponse(200, [], (string) json_encode([
            'id'              => 'did:privy:noemail',
            'linked_accounts' => [['type' => 'wallet', 'address' => '0xdeadbeef']],
        ]));

    $token = privy_login_jwt(['sub' => 'did:privy:noemail'], $this);

    $response = $this->postJson('/api/v1/auth/privy-login', ['privy_token' => $token]);

    $response->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('error.code', 'NO_EMAIL_LINKED');

    expect(User::where('privy_user_id', 'did:privy:noemail')->count())->toBe(0);
});

it('links a non-Privy user that already owns the email and signs it in as a returning user', function (): void {
    // Privy proved inbox control, so the account created before Privy is
    // linked instead of refused (tests/Feature/Auth/PrivyAccountLinkTest.php
    // covers the unverified-email case).
    $existing = User::factory()->create([
        'email'         => 'taken@example.com',
        'privy_user_id' => null,
    ]);

    $token = privy_login_jwt([
        'sub'             => 'did:privy:legacyowner',
        'linked_accounts' => [['type' => 'email', 'address' => 'taken@example.com']],
    ], $this);

    $response = $this->postJson('/api/v1/auth/privy-login', ['privy_token' => $token]);

    $response->assertOk()
        ->assertJsonPath('data.user.id', $existing->id)
        ->assertJsonPath('data.is_new_user', false);

    expect(User::where('privy_user_id', 'did:privy:legacyowner')->count())->toBe(1)
        ->and(User::where('email', 'taken@example.com')->count())->toBe(1);
});

it('returns 409 EMAIL_ALREADY_EXISTS when the email belongs to a user linked to a different Privy identity', function (): void {
    User::factory()->create([
        'email'           => 'taken@example.com',
        'privy_user_id'   => 'did:privy:firstowner',
        'privy_linked_at' => now(),
    ]);

    $token = privy_login_jwt([
        'sub'             => 'did:privy:tryingtotakeover',
        'linked_accounts' => [['type' => 'email', 'address' => 'taken@example.com']],
    ], $this);

    $response = $this->postJson('/api/v1/auth/privy-login', ['privy_token' => $token]);

    $response->assertStatus(409)
        ->assertJsonPath('success', false)
        ->assertJsonPath('error.code', 'EMAIL_ALREADY_EXISTS');

    expect(User::where('privy_user_id', 'did:privy:tryingtotakeover')->count())->toBe(0)
        ->and(User::where('email', 'taken@example.com')->value('privy_user_id'))->toBe('did:privy:firstowner');
});

it('returns is_new_user=false and the existing user on a returning login', function (): void {
    $existing = User::factory()->create([
        'email'           => 'returning@example.com',
        'privy_user_id'   => 'did:privy:returning',
        'privy_linked_at' => now(),
    ]);

    $token = privy_login_jwt([
        'sub'             => 'did:privy:returning',
        'linked_accounts' => [['type' => 'email', 'address' => 'returning@example.com']],
    ], $this);

    $response = $this->postJson('/api/v1/auth/privy-login', ['privy_token' => $token]);

    $response->assertOk()
        ->assertJsonPath('data.user.id', $existing->id)
        ->assertJsonPath('data.is_new_user', false);

    expect(User::where('privy_user_id', 'did:privy:returning')->count())->toBe(1);
});

it('uses "New User" when no name is supplied on signup', function (): void {
    $token = privy_login_jwt([
        'sub'             => 'did:privy:noname0123456789',
        'linked_accounts' => [['type' => 'email', 'address' => 'noname@example.com']],
    ], $this);

    $response = $this->postJson('/api/v1/auth/privy-login', ['privy_token' => $token]);

    $response->assertOk();
    expect(User::where('privy_user_id', 'did:privy:noname0123456789')->value('name'))->toBe('New User');
});

it('returns 401 INVALID_PRIVY_TOKEN for an invalid Privy token', function (): void {
    $response = $this->postJson('/api/v1/auth/privy-login', ['privy_token' => 'not-a-real-jwt']);

    $response->assertStatus(401)
        ->assertJsonPath('success', false)
        ->assertJsonPath('error.code', 'INVALID_PRIVY_TOKEN');
});

it('returns 422 when privy_token field is missing', function (): void {
    $response = $this->postJson('/api/v1/auth/privy-login', []);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['privy_token']);
});

it('persists timezone on signup when supplied by mobile', function (): void {
    $token = privy_login_jwt([
        'sub'             => 'did:privy:tzsignup',
        'linked_accounts' => [['type' => 'email', 'address' => 'tzsignup@example.com']],
    ], $this);

    $response = $this->postJson('/api/v1/auth/privy-login', [
        'privy_token' => $token,
        'timezone'    => 'Europe/Vilnius',
    ]);

    $response->assertOk();
    expect(User::where('privy_user_id', 'did:privy:tzsignup')->value('timezone'))
        ->toBe('Europe/Vilnius');
});

it('updates timezone on returning login when device tz changes', function (): void {
    User::factory()->create([
        'email'           => 'tzupdate@example.com',
        'privy_user_id'   => 'did:privy:tzupdate',
        'privy_linked_at' => now(),
        'timezone'        => 'America/Los_Angeles',
    ]);

    $token = privy_login_jwt([
        'sub'             => 'did:privy:tzupdate',
        'linked_accounts' => [['type' => 'email', 'address' => 'tzupdate@example.com']],
    ], $this);

    $this->postJson('/api/v1/auth/privy-login', [
        'privy_token' => $token,
        'timezone'    => 'Europe/Vilnius',
    ])->assertOk();

    expect(User::where('privy_user_id', 'did:privy:tzupdate')->value('timezone'))
        ->toBe('Europe/Vilnius');
});

it('silently drops a malformed timezone string rather than failing the login', function (): void {
    $token = privy_login_jwt([
        'sub'             => 'did:privy:bogustz',
        'linked_accounts' => [['type' => 'email', 'address' => 'bogus@example.com']],
    ], $this);

    $response = $this->postJson('/api/v1/auth/privy-login', [
        'privy_token' => $token,
        'timezone'    => 'Mars/Olympus_Mons',
    ]);

    $response->assertOk();
    expect(User::where('privy_user_id', 'did:privy:bogustz')->value('timezone'))->toBeNull();
});

it('treats a missing timezone field as a no-op (backwards compat)', function (): void {
    $token = privy_login_jwt([
        'sub'             => 'did:privy:notzfield',
        'linked_accounts' => [['type' => 'email', 'address' => 'notz@example.com']],
    ], $this);

    $this->postJson('/api/v1/auth/privy-login', ['privy_token' => $token])
        ->assertOk();

    expect(User::where('privy_user_id', 'did:privy:notzfield')->value('timezone'))->toBeNull();
});

it('refuses a token issued before its account was deleted and opens no new account', function (): void {
    // An older app build keeps the Privy session of a deleted account and
    // signs in with it again right after the deletion.
    ErasedPrivyIdentities::record('did:privy:deleted0123456789', now());
    $usersBefore = User::query()->count();

    $token = privy_login_jwt([
        'sub'             => 'did:privy:deleted0123456789',
        'iat'             => time() - 120,
        'linked_accounts' => [['type' => 'email', 'address' => 'gone@example.com', 'verified_at' => time() - 300]],
    ], $this);

    $this->postJson('/api/v1/auth/privy-login', ['privy_token' => $token])
        ->assertStatus(401)
        ->assertJsonPath('success', false)
        ->assertJsonPath('error.code', 'ACCOUNT_DELETED');

    expect(User::query()->count())->toBe($usersBefore)
        ->and(User::query()->where('email', 'gone@example.com')->exists())->toBeFalse();
});

it('lets the same identity open a new account with a sign-in made after the deletion', function (): void {
    ErasedPrivyIdentities::record('did:privy:deleted0123456789', now()->subMinutes(10));

    $token = privy_login_jwt([
        'sub'             => 'did:privy:deleted0123456789',
        'iat'             => time() - 60,
        'linked_accounts' => [['type' => 'email', 'address' => 'back-again@example.com', 'verified_at' => time() - 100]],
    ], $this);

    $this->postJson('/api/v1/auth/privy-login', ['privy_token' => $token])
        ->assertOk()
        ->assertJsonPath('data.is_new_user', true);
});

it('refuses a blocked account and issues no token', function (): void {
    $user = User::factory()->create([
        'privy_user_id' => 'did:privy:blocked0123456789',
        'email'         => 'blocked@example.com',
        'blocked_at'    => now(),
    ]);
    $token = privy_login_jwt([
        'sub'             => 'did:privy:blocked0123456789',
        'linked_accounts' => [['type' => 'email', 'address' => 'blocked@example.com', 'verified_at' => time() - 100]],
    ], $this);

    $this->postJson('/api/v1/auth/privy-login', ['privy_token' => $token])
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'ERR_AUTH_009');

    expect($user->tokens()->count())->toBe(0);
});

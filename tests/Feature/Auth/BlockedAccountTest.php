<?php

declare(strict_types=1);

use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;

/*
 * An operator can block an account (user:block). A blocked account cannot
 * use its tokens, API keys or web session, and cannot sign in again.
 */

function blockedAccountAdmin(): User
{
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

it('refuses the API tokens of a blocked account', function (): void {
    $user = User::factory()->create();
    $token = $user->createToken('test', ['read', 'write', 'delete'])->plainTextToken;

    $this->withToken($token)->getJson('/api/auth/user')->assertOk();

    $user->forceFill(['blocked_at' => now()])->save();
    app('auth')->forgetGuards();

    $this->withToken($token)->getJson('/api/auth/user')
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'ERR_AUTH_009');
});

it('ends the web session of a blocked account', function (): void {
    $user = User::factory()->create(['blocked_at' => now()]);

    $this->actingAs($user, 'web')->get('/dashboard')->assertRedirect('/login');

    $this->assertGuest('web');
});

it('refuses the API keys of a blocked account', function (): void {
    $user = User::factory()->create(['blocked_at' => now()]);
    $created = ApiKey::createForUser($user, ['name' => 'test', 'permissions' => ['read']]);

    $this->withToken($created['plain_key'])->getJson('/api/v2/accounts')
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'ERR_AUTH_009');
});

it('blocks an account, ends its access and writes an audit row', function (): void {
    $admin = blockedAccountAdmin();
    $user = User::factory()->create(['email' => 'probe@example.com']);
    $user->createToken('recon', ['read']);

    $exit = Artisan::call('user:block', [
        'email'            => 'probe@example.com',
        '--reason'         => 'Probing the card API',
        '--operator-email' => $admin->email,
    ]);

    $user->refresh();
    expect($exit)->toBe(0)
        ->and($user->blocked_at)->not->toBeNull()
        ->and($user->blocked_reason)->toBe('Probing the card API')
        ->and($user->tokens()->count())->toBe(0)
        ->and(App\Domain\Compliance\Models\AuditLog::query()->where('action', 'auth.account_blocked')->where('auditable_id', (string) $user->id)->exists())->toBeTrue();
});

it('unblocks an account', function (): void {
    $admin = blockedAccountAdmin();
    $user = User::factory()->create(['email' => 'back@example.com', 'blocked_at' => now(), 'blocked_reason' => 'x']);

    expect(Artisan::call('user:unblock', ['email' => 'back@example.com', '--operator-email' => $admin->email]))->toBe(0)
        ->and($user->fresh()?->blocked_at)->toBeNull()
        ->and(App\Domain\Compliance\Models\AuditLog::query()->where('action', 'auth.account_unblocked')->exists())->toBeTrue();
});

it('refuses to block without an admin operator', function (): void {
    $user = User::factory()->create(['email' => 'probe2@example.com']);
    $other = User::factory()->create();

    expect(Artisan::call('user:block', ['email' => 'probe2@example.com', '--reason' => 'x', '--operator-email' => $other->email]))->toBe(1)
        ->and($user->fresh()?->blocked_at)->toBeNull();
});

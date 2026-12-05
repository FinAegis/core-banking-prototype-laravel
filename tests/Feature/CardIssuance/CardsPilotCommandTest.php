<?php

/**
 * php artisan cards:pilot list|add|remove|import-env: an admin operator
 * manages who may get a card without editing the server's .env.
 */

declare(strict_types=1);

use App\Domain\AccountProvisioning\Models\FeatureGrant;
use App\Domain\CardIssuance\Providers\CardProviderSelector;
use App\Domain\Compliance\Models\AuditLog;
use App\Domain\User\Values\UserRoles;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    config([
        'cardissuance.providers.enabled'          => 'lepo',
        'cardissuance.providers.lepo_pilot_only'  => true,
        'cardissuance.providers.lepo_pilot_users' => '',
    ]);
    Role::firstOrCreate(['name' => UserRoles::ADMIN->value, 'guard_name' => 'web']);
    $this->operator = User::factory()->create(['email' => 'op@example.com']);
    $this->operator->assignRole(UserRoles::ADMIN->value);
});

it('adds a user by email, case-insensitive, and lets them through the pilot', function (): void {
    $user = User::factory()->create(['email' => 'pilot@example.com']);

    $this->artisan('cards:pilot', ['action' => 'add', 'email' => 'Pilot@Example.com', '--operator-email' => 'op@example.com', '--note' => 'Asked by the owner'])
        ->expectsOutputToContain('Cards are on for pilot@example.com')
        ->assertExitCode(0);

    expect(CardProviderSelector::passesLepoPilot($user))->toBeTrue()
        ->and(FeatureGrant::query()->sole()->note)->toBe('Asked by the owner')
        ->and(AuditLog::query()->where('action', 'feature_grant.granted')->sole()->metadata)->toMatchArray(['via' => 'console', 'operator_user_id' => $this->operator->id]);
});

it('says so when the user already has cards', function (): void {
    User::factory()->create(['email' => 'pilot@example.com']);
    $this->artisan('cards:pilot', ['action' => 'add', 'email' => 'pilot@example.com', '--operator-email' => 'op@example.com'])->assertExitCode(0);

    $this->artisan('cards:pilot', ['action' => 'add', 'email' => 'pilot@example.com', '--operator-email' => 'op@example.com'])
        ->expectsOutputToContain('already')
        ->assertExitCode(0);

    expect(FeatureGrant::query()->count())->toBe(1);
});

it('removes a user and warns when the .env setting still lets them in', function (): void {
    $user = User::factory()->create(['email' => 'pilot@example.com']);
    $this->artisan('cards:pilot', ['action' => 'add', 'email' => 'pilot@example.com', '--operator-email' => 'op@example.com'])->assertExitCode(0);
    config(['cardissuance.providers.lepo_pilot_users' => (string) $user->uuid]);

    $this->artisan('cards:pilot', ['action' => 'remove', 'email' => 'pilot@example.com', '--operator-email' => 'op@example.com'])
        ->expectsOutputToContain('CARD_PROVIDER_LEPO_PILOT_USERS')
        ->assertExitCode(0);

    expect(FeatureGrant::query()->count())->toBe(0);
});

it('refuses an operator who is not an admin, and an unknown user', function (): void {
    User::factory()->create(['email' => 'plain@example.com']);
    User::factory()->create(['email' => 'pilot@example.com']);

    $this->artisan('cards:pilot', ['action' => 'add', 'email' => 'pilot@example.com', '--operator-email' => 'plain@example.com'])
        ->expectsOutputToContain('not an admin')
        ->assertExitCode(1);
    $this->artisan('cards:pilot', ['action' => 'add', 'email' => 'pilot@example.com'])
        ->expectsOutputToContain('--operator-email')
        ->assertExitCode(1);
    $this->artisan('cards:pilot', ['action' => 'add', 'email' => 'nobody@example.com', '--operator-email' => 'op@example.com'])
        ->expectsOutputToContain('No user')
        ->assertExitCode(1);
    $this->artisan('cards:pilot', ['action' => 'fly', 'email' => 'pilot@example.com', '--operator-email' => 'op@example.com'])
        ->assertExitCode(1);

    expect(FeatureGrant::query()->count())->toBe(0);
});

it('copies the users from the .env setting into the database, once', function (): void {
    $byUuid = User::factory()->create(['email' => 'one@example.com']);
    $byEmail = User::factory()->create(['email' => 'two@example.com']);
    config(['cardissuance.providers.lepo_pilot_users' => $byUuid->uuid . ',TWO@example.com,ghost@example.com']);

    expect(Artisan::call('cards:pilot', ['action' => 'import-env', '--operator-email' => 'op@example.com']))->toBe(0)
        ->and(Artisan::output())->toContain('2 added, 0 already in the database, 1 not found.');
    expect(Artisan::call('cards:pilot', ['action' => 'import-env', '--operator-email' => 'op@example.com']))->toBe(0)
        ->and(Artisan::output())->toContain('0 added, 2 already in the database, 1 not found.');

    expect(FeatureGrant::query()->pluck('user_id')->sort()->values()->all())->toBe([$byUuid->id, $byEmail->id]);
});

it('lists everyone with cards and where each one comes from, without needing an operator', function (): void {
    $granted = User::factory()->create(['email' => 'granted@example.com']);
    $fromEnv = User::factory()->create(['email' => 'env@example.com']);
    $this->artisan('cards:pilot', ['action' => 'add', 'email' => 'granted@example.com', '--operator-email' => 'op@example.com'])->assertExitCode(0);
    config(['cardissuance.providers.lepo_pilot_users' => (string) $fromEnv->uuid]);

    expect(Artisan::call('cards:pilot', ['action' => 'list']))->toBe(0);
    $output = Artisan::output();
    $lines = explode("\n", $output);
    $row = static fn (string $email): string => (string) collect($lines)->first(fn (string $line): bool => str_contains($line, $email));

    expect($row('granted@example.com'))->toContain('database')
        ->and(str_contains($row('granted@example.com'), '.env setting'))->toBeFalse()
        ->and($row('env@example.com'))->toContain('.env setting')
        ->and($output)->toContain('2 users can get a card.');
});

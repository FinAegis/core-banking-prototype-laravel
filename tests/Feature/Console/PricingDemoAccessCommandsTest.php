<?php

/**
 * pricing:early-prices and subscription:gift-pro: an operator shows the
 * prices to chosen people before the start date and gives them Pro.
 */

declare(strict_types=1);

use App\Domain\AccountProvisioning\Enums\GrantedFeature;
use App\Domain\AccountProvisioning\Services\FeatureGrants;
use App\Domain\Subscription\Projections\SubscriptionProjection;
use App\Domain\User\Values\UserRoles;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    Role::firstOrCreate(['name' => UserRoles::ADMIN->value, 'guard_name' => 'web']);
    $this->admin = User::factory()->create(['email' => 'admin@example.com']);
    $this->admin->assignRole(UserRoles::ADMIN->value);
    $this->user = User::factory()->create(['email' => 'person@example.com']);
});

it('adds, lists and removes a person with early prices', function (): void {
    $this->artisan('pricing:early-prices', ['action' => 'add', 'email' => 'Person@example.com', '--operator-email' => 'admin@example.com', '--note' => 'Investor demo'])
        ->expectsOutputToContain('Early prices are on for person@example.com.')
        ->assertSuccessful();
    expect(app(FeatureGrants::class)->has($this->user, GrantedFeature::EarlyPrices))->toBeTrue();

    $this->artisan('pricing:early-prices', ['action' => 'list'])
        ->expectsOutputToContain('person@example.com')
        ->assertSuccessful();

    $this->artisan('pricing:early-prices', ['action' => 'remove', 'email' => 'person@example.com', '--operator-email' => 'admin@example.com'])
        ->expectsOutputToContain('Early prices are off for person@example.com.')
        ->assertSuccessful();
    expect(app(FeatureGrants::class)->has($this->user, GrantedFeature::EarlyPrices))->toBeFalse();
});

it('gives, lists and revokes a Pro gift', function (): void {
    $this->artisan('subscription:gift-pro', ['action' => 'give', 'email' => 'person@example.com', '--months' => '3', '--operator-email' => 'admin@example.com'])
        ->expectsOutputToContain('person@example.com has Zelta Pro as a gift until')
        ->assertSuccessful();
    expect(app(SubscriptionProjection::class)->for($this->user)['tier'])->toBe('pro');

    $this->artisan('subscription:gift-pro', ['action' => 'give', 'email' => 'person@example.com', '--operator-email' => 'admin@example.com'])
        ->expectsOutputToContain('already has a Pro gift')
        ->assertSuccessful();

    $this->artisan('subscription:gift-pro', ['action' => 'list'])
        ->expectsOutputToContain('person@example.com')
        ->assertSuccessful();

    $this->artisan('subscription:gift-pro', ['action' => 'revoke', 'email' => 'person@example.com', '--operator-email' => 'admin@example.com'])
        ->expectsOutputToContain('The Pro gift of person@example.com has ended.')
        ->assertSuccessful();
    expect(app(SubscriptionProjection::class)->for($this->user)['tier'])->toBe('free');
});

it('refuses an operator who is not an admin', function (string $command, string $action): void {
    $this->artisan($command, ['action' => $action, 'email' => 'person@example.com', '--operator-email' => 'person@example.com'])
        ->expectsOutputToContain('not found or not an admin')
        ->assertFailed();
})->with([
    ['pricing:early-prices', 'add'],
    ['subscription:gift-pro', 'give'],
]);

it('refuses a gift length out of range', function (): void {
    $this->artisan('subscription:gift-pro', ['action' => 'give', 'email' => 'person@example.com', '--months' => '0', '--operator-email' => 'admin@example.com'])
        ->expectsOutputToContain('from 1 to 24 months')
        ->assertFailed();
});

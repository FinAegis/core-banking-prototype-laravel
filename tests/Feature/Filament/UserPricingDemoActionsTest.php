<?php

/**
 * Admin → System → Users: show the prices early to one person, and give or
 * end a Pro gift.
 */

declare(strict_types=1);

use App\Domain\AccountProvisioning\Enums\GrantedFeature;
use App\Domain\AccountProvisioning\Services\FeatureGrants;
use App\Domain\Subscription\Projections\SubscriptionProjection;
use App\Filament\Admin\Resources\UserResource\Pages\ListUsers;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setServingStatus(true);

    $this->admin = User::factory()->withAdminRole()->create();
    $this->actingAs($this->admin);
});

it('shows and hides the prices early for a user', function (): void {
    $user = User::factory()->create();

    Livewire::test(ListUsers::class)
        ->assertTableActionVisible('showEarlyPrices', $user)
        ->assertTableActionHidden('hideEarlyPrices', $user)
        ->callTableAction('showEarlyPrices', $user, ['note' => 'Investor demo'])
        ->assertHasNoTableActionErrors()
        ->assertNotified();
    expect(app(FeatureGrants::class)->has($user, GrantedFeature::EarlyPrices))->toBeTrue();

    Livewire::test(ListUsers::class)
        ->assertTableActionVisible('hideEarlyPrices', $user)
        ->callTableAction('hideEarlyPrices', $user)
        ->assertNotified();
    expect(app(FeatureGrants::class)->has($user, GrantedFeature::EarlyPrices))->toBeFalse();
});

it('gives and ends a Pro gift', function (): void {
    $user = User::factory()->create();

    Livewire::test(ListUsers::class)
        ->assertTableActionVisible('giveProGift', $user)
        ->assertTableActionHidden('endProGift', $user)
        ->callTableAction('giveProGift', $user, ['months' => 3, 'note' => 'Investor demo'])
        ->assertHasNoTableActionErrors()
        ->assertNotified();
    expect(app(SubscriptionProjection::class)->for($user)['plan'])->toBe('pro_gift');

    Livewire::test(ListUsers::class)
        ->assertTableActionVisible('endProGift', $user)
        ->callTableAction('endProGift', $user)
        ->assertNotified();
    expect(app(SubscriptionProjection::class)->for($user)['tier'])->toBe('free');
});

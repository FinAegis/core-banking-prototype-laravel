<?php

/**
 * ADMIN_HIDDEN_ITEMS hides single admin menu items inside a visible group,
 * and admin pages follow ADMIN_MODULES like the resources do.
 */

declare(strict_types=1);

use App\Filament\Admin\Pages\Modules;
use App\Filament\Admin\Pages\PluginMarketplace;
use App\Filament\Admin\Pages\Settings;
use App\Filament\Admin\Pages\SubProducts;
use App\Filament\Admin\Resources\AccountResource;
use App\Filament\Admin\Resources\RewardQuestResource;
use App\Filament\Admin\Resources\UserBankPreferenceResource;

afterEach(function (): void {
    config(['brand.admin_modules' => null, 'brand.admin_hidden_items' => []]);
});

it('hides a listed resource inside a visible group', function (): void {
    config(['brand.admin_modules' => ['Banking'], 'brand.admin_hidden_items' => ['RewardQuestResource', 'UserBankPreferenceResource']]);

    expect(RewardQuestResource::shouldRegisterNavigation())->toBeFalse()
        ->and(UserBankPreferenceResource::shouldRegisterNavigation())->toBeFalse()
        ->and(AccountResource::shouldRegisterNavigation())->toBeTrue();
});

it('hides a listed resource when every group is shown', function (): void {
    config(['brand.admin_modules' => null, 'brand.admin_hidden_items' => ['RewardQuestResource']]);

    expect(RewardQuestResource::shouldRegisterNavigation())->toBeFalse()
        ->and(AccountResource::shouldRegisterNavigation())->toBeTrue();
});

it('hides listed admin pages', function (): void {
    config(['brand.admin_modules' => ['System'], 'brand.admin_hidden_items' => ['PluginMarketplace', 'SubProducts']]);

    expect(PluginMarketplace::shouldRegisterNavigation())->toBeFalse()
        ->and(SubProducts::shouldRegisterNavigation())->toBeFalse()
        ->and(Settings::shouldRegisterNavigation())->toBeTrue()
        ->and(Modules::shouldRegisterNavigation())->toBeTrue();
});

it('hides admin pages whose group is not in ADMIN_MODULES', function (): void {
    config(['brand.admin_modules' => ['Banking']]);

    expect(Settings::shouldRegisterNavigation())->toBeFalse()
        ->and(PluginMarketplace::shouldRegisterNavigation())->toBeFalse();
});

it('shows everything when nothing is hidden', function (): void {
    expect(RewardQuestResource::shouldRegisterNavigation())->toBeTrue()
        ->and(PluginMarketplace::shouldRegisterNavigation())->toBeTrue()
        ->and(Settings::shouldRegisterNavigation())->toBeTrue();
});

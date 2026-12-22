<?php

/**
 * Balances are booked only through the ledger. The asset page shows them, and
 * nobody can add, change or delete one there by hand.
 */

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Asset\Models\Asset;
use App\Filament\Admin\Resources\AssetResource\Pages\ViewAsset;
use App\Filament\Admin\Resources\AssetResource\RelationManagers\AccountBalancesRelationManager;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

it('shows the balances of an asset and offers no way to change them by hand', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setServingStatus(true);
    $this->actingAs(User::factory()->withAdminRole()->createOne());
    $asset = Asset::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
    $balance = AccountBalance::query()->create([
        'account_uuid' => Account::factory()->createOne()->uuid,
        'asset_code'   => 'USD',
        'balance'      => 1250,
    ]);

    Livewire::test(AccountBalancesRelationManager::class, ['ownerRecord' => $asset, 'pageClass' => ViewAsset::class])
        ->assertCanSeeTableRecords([$balance])
        ->assertTableActionDoesNotExist('create')
        ->assertTableActionDoesNotExist('edit')
        ->assertTableActionDoesNotExist('delete')
        ->assertTableBulkActionDoesNotExist('delete');
});

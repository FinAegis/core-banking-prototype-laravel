<?php

/**
 * An asset is never deleted, only switched off. Its settlements, transfers
 * between custodians and exchange rates are financial records, and deleting
 * the asset used to delete them too.
 */

declare(strict_types=1);

use App\Domain\Asset\Models\Asset;
use App\Filament\Admin\Resources\AssetResource;
use App\Filament\Admin\Resources\AssetResource\Pages\EditAsset;
use App\Filament\Admin\Resources\AssetResource\Pages\ListAssets;
use App\Filament\Admin\Resources\AssetResource\Pages\ViewAsset;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

function deletableAsset(string $code = 'DELME'): Asset
{
    return Asset::firstOrCreate(['code' => $code], ['name' => 'Test asset', 'type' => 'custom', 'precision' => 2, 'is_active' => true]);
}

it('offers no way to delete an asset in the admin panel', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setServingStatus(true);
    $this->actingAs(User::factory()->withAdminRole()->createOne());
    $asset = deletableAsset();

    Livewire::test(ListAssets::class)
        ->assertTableActionDoesNotExist('delete')
        ->assertTableBulkActionDoesNotExist('delete')
        ->assertTableBulkActionExists('deactivate');
    Livewire::test(EditAsset::class, ['record' => $asset->getKey()])->assertActionDoesNotExist('delete');
    Livewire::test(ViewAsset::class, ['record' => $asset->getKey()])->assertActionDoesNotExist('delete');

    expect(AssetResource::canDelete($asset))->toBeFalse()
        ->and(AssetResource::canDeleteAny())->toBeFalse();
});

it('refuses to delete an asset that has records', function (string $table, array $row): void {
    deletableAsset();
    deletableAsset('OTHER');
    DB::table($table)->insert($row + ['created_at' => now(), 'updated_at' => now()]);

    // A transaction of its own, so that PostgreSQL can go on after the refusal.
    expect(fn () => DB::transaction(fn () => DB::table('assets')->where('code', 'DELME')->delete()))
        ->toThrow(QueryException::class)
        ->and(DB::table($table)->count())->toBe(1);
})->with([
    'a settlement' => ['settlements', [
        'id'           => 'set-1', 'type' => 'net', 'from_custodian' => 'a', 'to_custodian' => 'b', 'asset_code' => 'DELME',
        'gross_amount' => 100, 'net_amount' => 100, 'status' => 'completed',
    ]],
    'a rate from it' => ['exchange_rates', ['from_asset_code' => 'DELME', 'to_asset_code' => 'OTHER', 'rate' => '1.5', 'valid_at' => '2026-12-01 00:00:00']],
    'a rate to it'   => ['exchange_rates', ['from_asset_code' => 'OTHER', 'to_asset_code' => 'DELME', 'rate' => '1.5', 'valid_at' => '2026-12-01 00:00:00']],
]);

it('keeps every foreign key to assets from deleting rows', function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Only MySQL and MariaDB had the wrong rule.');
    }

    $rules = DB::select(
        'select table_name as t, constraint_name as c, delete_rule as r from information_schema.referential_constraints '
        . 'where constraint_schema = database() and referenced_table_name = ?',
        ['assets'],
    );

    expect(count($rules))->toBeGreaterThanOrEqual(7)
        ->and(array_values(array_filter($rules, fn (object $rule): bool => ! in_array($rule->r, ['RESTRICT', 'NO ACTION'], true))))->toBe([]);
});

it('adds a foreign key that is missing, so that an interrupted migration can run again', function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('The migration runs on MySQL and MariaDB only.');
    }

    $migration = require database_path('migrations/2026_12_22_000003_keep_records_when_an_asset_is_deleted.php');

    // Nothing is read while pretending, so every key looks missing.
    $statements = array_column(DB::pretend(fn () => $migration->up()), 'query');

    expect(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'ON DELETE RESTRICT')))->toHaveCount(6)
        ->and(implode("\n", $statements))->toContain('ADD CONSTRAINT `settlements_asset_code_foreign` FOREIGN KEY (`asset_code`)')
        ->and(implode("\n", $statements))->not->toContain('DROP FOREIGN KEY');
});

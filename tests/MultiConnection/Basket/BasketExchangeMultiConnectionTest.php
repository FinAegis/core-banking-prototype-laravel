<?php

declare(strict_types=1);

namespace Tests\MultiConnection\Basket;

use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Asset\Models\Asset;
use App\Domain\Asset\Models\ExchangeRate;
use App\Domain\Basket\Models\BasketAsset;
use App\Domain\Basket\Services\BasketAccountService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Support\LedgerBalances;

// Composing and splitting a basket write the balances on the tenant
// connection while the basket is defined on the default one. On SQLite both
// are one database, so this runs them on separate database sessions.
it('composes and splits a basket with every balance on the tenant connection', function (): void {
    foreach (['USD', 'EUR'] as $code) {
        Asset::factory()->create(['code' => $code, 'name' => $code, 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
    }
    ExchangeRate::factory()->create(['from_asset_code' => 'EUR', 'to_asset_code' => 'USD', 'rate' => 1.0, 'valid_at' => now(), 'expires_at' => null, 'is_active' => true]);
    Cache::flush();
    $basket = BasketAsset::create(['code' => 'PAIR', 'name' => 'Pair', 'type' => 'fixed', 'rebalance_frequency' => 'never', 'is_active' => true]);
    $basket->components()->createMany([['asset_code' => 'USD', 'weight' => 60.0], ['asset_code' => 'EUR', 'weight' => 40.0]]);
    $account = Account::factory()->create(['uuid' => (string) Str::uuid(), 'frozen' => false]);
    LedgerBalances::seed($account->uuid, 'USD', 600);
    LedgerBalances::seed($account->uuid, 'EUR', 400);
    $held = fn (): array => AccountBalance::query()->where('account_uuid', $account->uuid)->orderBy('asset_code')->pluck('balance', 'asset_code')->map(fn ($balance): int => (int) $balance)->all();

    app(BasketAccountService::class)->composeBasket($account, 'PAIR', 100_000);
    expect($held())->toBe(['EUR' => 0, 'PAIR' => 100_000, 'USD' => 0]);

    app(BasketAccountService::class)->decomposeBasket($account, 'PAIR', 50_000);
    expect($held())->toBe(['EUR' => 200, 'PAIR' => 50_000, 'USD' => 300])
        ->and(LedgerPosting::query()->where('kind', 'conversion')->count())->toBe(2);
});

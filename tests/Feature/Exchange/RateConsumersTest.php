<?php

declare(strict_types=1);

use App\Domain\AI\MCP\Tools\Account\AccountBalanceTool;
use App\Domain\Asset\Models\ExchangeRate;
use App\Domain\Asset\Services\ExchangeRateService;
use App\Domain\Wallet\Services\NativeTokenUsdPrices;
use App\Http\Controllers\BlockchainWalletController;

it('adds each MCP balance to the USD total at its real rate and leaves out one without a rate', function (): void {
    $rates = Mockery::mock(ExchangeRateService::class);
    $rates->shouldReceive('getRate')->with('EUR', 'USD')->andReturn(tap(new ExchangeRate(), fn (ExchangeRate $r) => $r->rate = '1.0801000000'));
    $rates->shouldReceive('getRate')->with('XAU', 'USD')->andReturnNull();
    app()->instance(ExchangeRateService::class, $rates);

    $tool = app(AccountBalanceTool::class);
    $total = (new ReflectionMethod($tool, 'calculateTotalValueInUsd'))->invoke($tool, [
        ['asset_code' => 'USD', 'balance' => 50.0],
        ['asset_code' => 'EUR', 'balance' => 100.0],
        ['asset_code' => 'XAU', 'balance' => 2.0],
    ]);

    // 50 + 100 x 1.0801; gold has no rate and is not counted 1:1 as dollars.
    expect($total)->toBe(158.01);
});

it('shows web wallet USD values from market prices, with Polygon priced as POL', function (): void {
    $prices = Mockery::mock(NativeTokenUsdPrices::class);
    $prices->shouldReceive('usd')->andReturnUsing(fn (string $s): ?string => ['ETH' => '1530.8300000000', 'BTC' => '61000.0000000000', 'POL' => '0.0662100000'][$s] ?? null);
    app()->instance(NativeTokenUsdPrices::class, $prices);

    $controller = app(BlockchainWalletController::class);
    $chains = (new ReflectionMethod($controller, 'getSupportedChains'))->invoke($controller);
    $rates = (new ReflectionMethod($controller, 'getUsdRates'))->invoke($controller, $chains);

    expect($rates)->toBe(['ETH' => 1530.83, 'BTC' => 61000.0, 'MATIC' => 0.06621, 'BNB' => null]);
});

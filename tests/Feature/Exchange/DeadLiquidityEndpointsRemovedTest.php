<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/*
 * v7.18.0 removed adding and removing liquidity, so no liquidity position can
 * exist. The endpoints that only served positions (rewards, positions and
 * impermanent-loss protection) are gone; pools, swaps and analytics stay.
 */
it('no longer registers the endpoints that need a liquidity position', function (string $name): void {
    expect(Route::has($name))->toBeFalse();
})->with([
    'api.liquidity.positions',
    'api.liquidity.claim-rewards',
    'api.liquidity.il-protection.calculate',
    'api.liquidity.il-protection.enable',
    'api.liquidity.il-protection.process-claims',
    'api.liquidity.il-protection.fund-requirements',
]);

it('keeps the pool, swap and analytics endpoints', function (string $name): void {
    expect(Route::has($name))->toBeTrue();
})->with([
    'api.liquidity.pools.index',
    'api.liquidity.pools.show',
    'api.liquidity.pools.create',
    'api.liquidity.swap',
    'api.liquidity.analytics',
]);

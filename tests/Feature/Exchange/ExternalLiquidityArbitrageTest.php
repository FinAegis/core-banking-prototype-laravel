<?php

declare(strict_types=1);

use App\Domain\Exchange\Contracts\IExternalExchangeConnector;
use App\Domain\Exchange\Services\ExchangeService;
use App\Domain\Exchange\Services\ExternalExchangeConnectorRegistry;
use App\Domain\Exchange\Services\ExternalLiquidityService;
use App\Domain\Exchange\ValueObjects\ExternalTicker;
use Brick\Math\BigDecimal;

/*
 * findArbitrageOpportunities() read buy_orders/sell_orders, but
 * ExchangeService::getOrderBook() returns bids/asks, so it always found
 * nothing; past that it called getAllBids()/getAllAsks(), which the registry
 * does not have. It now compares the internal best bid and ask with each
 * available exchange's ticker.
 */

function arbitrageTicker(string $exchange, string $bid, string $ask): ExternalTicker
{
    return new ExternalTicker(
        baseCurrency: 'BTC',
        quoteCurrency: 'EUR',
        bid: BigDecimal::of($bid),
        ask: BigDecimal::of($ask),
        last: BigDecimal::of($bid),
        volume24h: BigDecimal::zero(),
        high24h: BigDecimal::of($ask),
        low24h: BigDecimal::of($bid),
        change24h: BigDecimal::zero(),
        timestamp: new DateTimeImmutable(),
        exchange: $exchange,
    );
}

/**
 * @param  array{bids: list<array{price: string, amount: string}>, asks: list<array{price: string, amount: string}>}  $orderBook
 * @param  array<string, IExternalExchangeConnector>  $connectors
 */
function arbitrageService(array $orderBook, array $connectors): ExternalLiquidityService
{
    $exchange = Mockery::mock(ExchangeService::class);
    $exchange->shouldReceive('getOrderBook')->with('BTC', 'EUR')->andReturn($orderBook);

    $registry = Mockery::mock(ExternalExchangeConnectorRegistry::class);
    $registry->shouldReceive('available')->andReturn(collect($connectors));

    return new ExternalLiquidityService($registry, $exchange);
}

it('finds both arbitrage directions against an external ticker', function (): void {
    $binance = Mockery::mock(IExternalExchangeConnector::class);
    $binance->shouldReceive('getTicker')->with('BTC', 'EUR')->andReturn(arbitrageTicker('binance', '105', '99'));

    $failing = Mockery::mock(IExternalExchangeConnector::class);
    $failing->shouldReceive('getTicker')->andThrow(new RuntimeException('down'));

    $service = arbitrageService(
        ['bids' => [['price' => '100', 'amount' => '1']], 'asks' => [['price' => '102', 'amount' => '1']]],
        ['binance' => $binance, 'kraken' => $failing],
    );

    $opportunities = collect($service->findArbitrageOpportunities('BTC', 'EUR'))->keyBy('type');

    expect($opportunities)->toHaveCount(2)
        ->and($opportunities['buy_external_sell_internal']['external_exchange'])->toBe('binance')
        ->and($opportunities['buy_external_sell_internal']['external_price'])->toBe('99')
        ->and($opportunities['buy_external_sell_internal']['internal_price'])->toBe('100')
        ->and($opportunities['buy_external_sell_internal']['profit_percentage'])->toBe('1.010100')
        ->and($opportunities['buy_internal_sell_external']['external_price'])->toBe('105')
        ->and($opportunities['buy_internal_sell_external']['internal_price'])->toBe('102')
        ->and($opportunities['buy_internal_sell_external']['profit_percentage'])->toBe('2.941200');
});

it('finds nothing when the internal book is one-sided or prices do not cross', function (): void {
    $binance = Mockery::mock(IExternalExchangeConnector::class);
    $binance->shouldReceive('getTicker')->andReturn(arbitrageTicker('binance', '101', '101.5'));

    $oneSided = arbitrageService(['bids' => [['price' => '100', 'amount' => '1']], 'asks' => []], ['binance' => $binance]);
    $noCross = arbitrageService(
        ['bids' => [['price' => '100', 'amount' => '1']], 'asks' => [['price' => '102', 'amount' => '1']]],
        ['binance' => $binance],
    );

    expect($oneSided->findArbitrageOpportunities('BTC', 'EUR'))->toBe([])
        ->and($noCross->findArbitrageOpportunities('BTC', 'EUR'))->toBe([]);
});

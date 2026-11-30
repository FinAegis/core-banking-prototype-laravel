<?php

declare(strict_types=1);

use App\Domain\Exchange\Contracts\IExternalExchangeConnector;
use App\Domain\Exchange\Projections\Order;
use App\Domain\Exchange\Services\ExchangeService;
use App\Domain\Exchange\Services\ExternalExchangeConnectorRegistry;
use App\Domain\Exchange\Services\ExternalLiquidityService;
use App\Domain\Exchange\ValueObjects\ExternalTicker;
use Brick\Math\BigDecimal;
use Illuminate\Support\Str;

/*
 * alignPrices() and monitorPriceDivergence() read buy_orders/sell_orders, but
 * ExchangeService::getOrderBook() returns bids/asks, so they never saw an
 * internal price. monitorPriceDivergence() also imported a missing Order
 * model, called a registry method that does not exist and read the ticker as
 * an array.
 */

function priceCheckTicker(string $exchange, string $bid, string $ask): ExternalTicker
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

it('compares the internal best bid and ask with the external prices', function (): void {
    $exchange = Mockery::mock(ExchangeService::class);
    $exchange->shouldReceive('getOrderBook')->with('BTC', 'EUR')->andReturn([
        'bids' => [['price' => '100', 'amount' => '1']],
        'asks' => [['price' => '102', 'amount' => '1']],
    ]);

    $registry = Mockery::mock(ExternalExchangeConnectorRegistry::class);
    $registry->shouldReceive('getBestBid')->with('BTC', 'EUR')->andReturn(['price' => BigDecimal::of('100.5'), 'exchange' => 'binance']);
    $registry->shouldReceive('getBestAsk')->with('BTC', 'EUR')->andReturn(['price' => BigDecimal::of('101.5'), 'exchange' => 'binance']);

    $result = (new ExternalLiquidityService($registry, $exchange))->alignPrices('BTC', 'EUR', 1.0);

    expect($result['internal_best_bid'])->toBe('100')
        ->and($result['internal_best_ask'])->toBe('102')
        ->and($result['aligned'])->toBeFalse()
        ->and($result['actions_taken'])->toBe(['Prices are within acceptable deviation']);
});

it('reports how far each exchange is from the internal mid price', function (): void {
    Order::query()->create([
        'order_id'       => (string) Str::uuid(),
        'account_id'     => (string) Str::uuid(),
        'type'           => 'buy',
        'order_type'     => 'limit',
        'base_currency'  => 'BTC',
        'quote_currency' => 'EUR',
        'amount'         => '1',
        'price'          => '100',
        'status'         => 'open',
    ]);

    $exchange = Mockery::mock(ExchangeService::class);
    $exchange->shouldReceive('getOrderBook')->with('BTC', 'EUR')->andReturn([
        'bids' => [['price' => '100', 'amount' => '1']],
        'asks' => [['price' => '102', 'amount' => '1']],
    ]);

    $binance = Mockery::mock(IExternalExchangeConnector::class);
    $binance->shouldReceive('getTicker')->with('BTC', 'EUR')->andReturn(priceCheckTicker('binance', '103', '105'));

    $failing = Mockery::mock(IExternalExchangeConnector::class);
    $failing->shouldReceive('getTicker')->andThrow(new RuntimeException('down'));

    $registry = Mockery::mock(ExternalExchangeConnectorRegistry::class);
    $registry->shouldReceive('available')->andReturn(collect(['binance' => $binance, 'kraken' => $failing]));

    $divergences = (new ExternalLiquidityService($registry, $exchange))->monitorPriceDivergence();

    expect($divergences)->toHaveKey('BTC/EUR');
    $pair = $divergences['BTC/EUR'];
    expect(BigDecimal::of($pair['internal_mid'])->isEqualTo('101'))->toBeTrue()
        ->and(array_keys($pair['external_prices']))->toBe(['binance'])
        ->and(BigDecimal::of($pair['external_prices']['binance']['mid'])->isEqualTo('104'))->toBeTrue()
        ->and(BigDecimal::of($pair['external_prices']['binance']['divergence'])->isGreaterThan('0'))->toBeTrue();
});

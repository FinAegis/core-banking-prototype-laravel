<?php

declare(strict_types=1);

use App\Domain\Exchange\Exceptions\RateProviderException;
use App\Domain\Exchange\Providers\AlchemyPriceProvider;
use App\Domain\Exchange\Services\EcbReferenceRates;
use App\Domain\Wallet\Services\NativeTokenUsdPrices;
use Tests\TestCase;

uses(TestCase::class);

/**
 * @param array<string, string> $usd
 */
function alchemyProvider(array $usd, ?string $usdToEur = '0.9258402000'): AlchemyPriceProvider
{
    $prices = Mockery::mock(NativeTokenUsdPrices::class);
    $prices->shouldReceive('usd')->andReturnUsing(fn (string $s): ?string => $usd[strtoupper($s)] ?? null);
    $prices->shouldReceive('isConfigured')->andReturn(true);
    $ecb = Mockery::mock(EcbReferenceRates::class);
    $ecb->shouldReceive('rate')->andReturnUsing(fn (string $from, string $to): ?string => match ("{$from}/{$to}") {
        'EUR/USD' => $usdToEur === null ? null : bcdiv('1', $usdToEur, 10),
        'USD/EUR' => $usdToEur,
        default   => null,
    });

    return new AlchemyPriceProvider($prices, $ecb);
}

it('gives crypto to USD and back from Alchemy prices', function (): void {
    $provider = alchemyProvider(['ETH' => '1530.8300000000', 'BTC' => '61000.0000000000']);

    expect($provider->getName())->toBe('alchemy')
        ->and($provider->getRate('ETH', 'USD')->rate)->toBe(1530.83)
        ->and(round($provider->getRate('USD', 'ETH')->rate, 10))->toBe(round(1 / 1530.83, 10))
        ->and(round($provider->getRate('BTC', 'ETH')->rate, 6))->toBe(round(61000 / 1530.83, 6));
});

it('treats MATIC as POL', function (): void {
    expect(alchemyProvider(['POL' => '0.0662100000'])->getRate('MATIC', 'USD')->rate)->toBe(0.06621);
});

it('gives crypto to an ECB currency through USD', function (): void {
    // 1530.83 USD per ETH x 0.9258402 EUR per USD = 1417.304 EUR
    expect(round(alchemyProvider(['ETH' => '1530.8300000000'])->getRate('ETH', 'EUR')->rate, 3))->toBe(1417.304);
});

it('supports a pair only when one side is a known crypto token', function (): void {
    $provider = alchemyProvider([]);

    expect($provider->supportsPair('ETH', 'USD'))->toBeTrue()
        ->and($provider->supportsPair('EUR', 'SOL'))->toBeTrue()
        ->and($provider->supportsPair('EUR', 'USD'))->toBeFalse()
        ->and($provider->supportsPair('XAU', 'USD'))->toBeFalse()
        ->and($provider->supportsPair('BNB', 'USD'))->toBeFalse();
});

it('throws instead of guessing when a price is missing', function (): void {
    expect(fn () => alchemyProvider([])->getRate('ETH', 'USD'))->toThrow(RateProviderException::class);
    expect(fn () => alchemyProvider(['ETH' => '1530.8300000000'], null)->getRate('ETH', 'EUR'))->toThrow(RateProviderException::class);
});

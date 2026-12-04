<?php

declare(strict_types=1);

use App\Domain\Asset\Models\ExchangeRate;
use App\Domain\Exchange\Contracts\IExchangeRateProvider;
use App\Domain\Exchange\Providers\AlchemyPriceProvider;
use App\Domain\Exchange\Providers\EcbReferenceRateProvider;
use App\Domain\Exchange\Services\EnhancedExchangeRateService;
use App\Domain\Exchange\Services\ExchangeRateProviderRegistry;
use App\Domain\Exchange\ValueObjects\ExchangeRateQuote;
use App\Providers\ExchangeRateProviderServiceProvider;
use Illuminate\Support\Facades\DB;

/**
 * The config file read with APP_ENV set as on a real server.
 *
 * @return array<string, mixed>
 */
function exchangeConfigFor(string $appEnv): array
{
    $previous = getenv('APP_ENV');
    $previousServer = $_SERVER['APP_ENV'] ?? null;
    $previousEnv = $_ENV['APP_ENV'] ?? null;
    putenv('APP_ENV=' . $appEnv);
    $_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = $appEnv;

    try {
        /** @var array<string, mixed> $config */
        $config = require base_path('config/exchange.php');

        return $config;
    } finally {
        putenv($previous === false ? 'APP_ENV' : 'APP_ENV=' . $previous);
        if ($previousServer === null) {
            unset($_SERVER['APP_ENV']);
        } else {
            $_SERVER['APP_ENV'] = $previousServer;
        }
        if ($previousEnv === null) {
            unset($_ENV['APP_ENV']);
        } else {
            $_ENV['APP_ENV'] = $previousEnv;
        }
    }
}

/**
 * @param array<string, mixed> $providers
 */
function freshRegistryFrom(array $providers, string $default = 'mock'): ExchangeRateProviderRegistry
{
    config(['exchange.providers' => $providers, 'exchange.default_provider' => $default, 'exchange.auto_refresh.enabled' => false]);
    app()->forgetInstance(ExchangeRateProviderRegistry::class);
    (new ExchangeRateProviderServiceProvider(app()))->boot();

    return app(ExchangeRateProviderRegistry::class);
}

it('uses Alchemy and the ECB in production and keeps the mock only elsewhere', function (): void {
    $production = exchangeConfigFor('production')['providers'];
    $demo = exchangeConfigFor('demo')['providers'];

    expect($production['mock']['enabled'])->toBeFalse()
        ->and($production['alchemy']['enabled'])->toBeTrue()
        ->and($production['ecb']['enabled'])->toBeTrue()
        ->and($demo['mock']['enabled'])->toBeTrue()
        ->and($demo['alchemy']['enabled'])->toBeFalse()
        ->and($demo['ecb']['enabled'])->toBeFalse();
});

it('registers the real providers without the mock, even though the default names the mock', function (): void {
    $providers = exchangeConfigFor('production')['providers'];

    $registry = freshRegistryFrom($providers, 'mock');

    expect($registry->has('mock'))->toBeFalse()
        ->and($registry->get('alchemy'))->toBeInstanceOf(AlchemyPriceProvider::class)
        ->and($registry->get('ecb'))->toBeInstanceOf(EcbReferenceRateProvider::class);
});

it('stores the name of the provider that answered, not "registry"', function (): void {
    $provider = Mockery::mock(IExchangeRateProvider::class);
    $provider->shouldReceive('getPriority')->andReturn(60);
    $provider->shouldReceive('supportsPair')->andReturn(true);
    $provider->shouldReceive('isAvailable')->andReturn(true);
    $provider->shouldReceive('getRate')->andReturn(new ExchangeRateQuote('EUR', 'USD', 1.0801, 1.08, 1.0802, 'ecb', now()));
    $registry = new ExchangeRateProviderRegistry();
    $registry->register('ecb', $provider);

    $row = (new EnhancedExchangeRateService($registry))->fetchAndStoreRate('EUR', 'USD');

    expect($row?->source)->toBe('ecb')
        ->and((string) $row?->rate)->toStartWith('1.0801');
});

it('returns the rate as a number from getRateWithFallback', function (): void {
    ExchangeRate::create([
        'from_asset_code' => 'EUR', 'to_asset_code' => 'USD', 'rate' => '1.0801000000',
        'source'          => 'ecb', 'is_active' => true, 'valid_at' => now(), 'expires_at' => now()->addMinutes(30),
    ]);

    $rate = app(EnhancedExchangeRateService::class)->getRateWithFallback('EUR', 'USD');

    expect($rate)->toBe(1.0801);
});

it('deletes the mock rows in production only and keeps rows an operator entered', function (string $env, int $left): void {
    foreach ([['registry', 'EUR'], ['Mock Exchange Rate Provider', 'GBP'], ['manual', 'CHF']] as $i => [$source, $code]) {
        ExchangeRate::create([
            'from_asset_code' => $code, 'to_asset_code' => 'USD', 'rate' => '1.1',
            'source'          => $source, 'is_active' => true, 'valid_at' => now()->subMinutes($i), 'expires_at' => now()->addMinutes(30),
        ]);
    }
    app()->detectEnvironment(fn () => $env);

    $migration = require base_path('database/migrations/2026_12_05_100000_remove_mock_exchange_rates.php');
    $migration->up();

    expect(DB::table('exchange_rates')->count())->toBe($left);
    if ($env === 'production') {
        expect(DB::table('exchange_rates')->value('source'))->toBe('manual');
    }
})->with([
    'production' => ['production', 1],
    'demo'       => ['demo', 3],
]);

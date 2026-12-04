<?php

declare(strict_types=1);

use App\Domain\Wallet\Services\NativeTokenUsdPrices;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    Cache::flush();
    config([
        'wallet.sponsorship.usd_prices.alchemy_api_key' => 'test-price-key',
        'wallet.sponsorship.usd_prices.base_url'        => 'https://prices.test/prices/v1',
    ]);
});

/**
 * @param array<string, array{0: string, 1: string}|string> $prices symbol => [value, lastUpdatedAt] or an error text
 *
 * @return array<string, mixed>
 */
function alchemyPrices(array $prices): array
{
    $data = [];
    foreach ($prices as $symbol => $price) {
        $data[] = is_string($price)
            ? ['symbol' => $symbol, 'prices' => [], 'error' => $price]
            : ['symbol' => $symbol, 'prices' => [['currency' => 'usd', 'value' => $price[0], 'lastUpdatedAt' => $price[1]]], 'error' => null];
    }

    return ['data' => $data];
}

it('asks Alchemy once for all tokens and returns each USD price', function (): void {
    $now = now()->toIso8601ZuluString();
    Http::fake(['prices.test/*' => Http::response(alchemyPrices([
        'ETH' => ['1530.83', $now], 'POL' => ['0.06621', $now], 'SOL' => ['62.24', $now],
    ]))]);

    $prices = app(NativeTokenUsdPrices::class);

    expect($prices->usd('POL'))->toBe('0.0662100000')
        ->and($prices->usd('ETH'))->toBe('1530.8300000000')
        ->and($prices->usd('SOL'))->toBe('62.2400000000');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r): bool => str_starts_with($r->url(), 'https://prices.test/prices/v1/test-price-key/tokens/by-symbol?')
        && str_contains($r->url(), 'symbols=ETH') && str_contains($r->url(), 'symbols=POL') && str_contains($r->url(), 'symbols=SOL')
        && str_contains($r->url(), 'symbols=BTC') && str_contains($r->url(), 'symbols=USDC') && str_contains($r->url(), 'symbols=USDT'));
});

it('sends no request and returns null when no Alchemy key is set', function (): void {
    config(['wallet.sponsorship.usd_prices.alchemy_api_key' => '']);
    Http::fake();

    expect(app(NativeTokenUsdPrices::class)->usd('ETH'))->toBeNull();

    Http::assertNothingSent();
});

it('ignores a price older than an hour', function (): void {
    Http::fake(['prices.test/*' => Http::response(alchemyPrices([
        'ETH' => ['1530.83', now()->subMinutes(61)->toIso8601ZuluString()],
        'SOL' => ['62.24', now()->subMinutes(59)->toIso8601ZuluString()],
    ]))]);

    $prices = app(NativeTokenUsdPrices::class);

    expect($prices->usd('ETH'))->toBeNull()
        ->and($prices->usd('SOL'))->toBe('62.2400000000');
});

it('returns null for a token error, a missing token or a value that is not a positive number', function (): void {
    $now = now()->toIso8601ZuluString();
    Http::fake(['prices.test/*' => Http::response(alchemyPrices([
        'ETH' => 'Token not found', 'POL' => ['0', $now], 'SOL' => ['abc', $now],
    ]))]);

    $prices = app(NativeTokenUsdPrices::class);

    expect($prices->usd('ETH'))->toBeNull()
        ->and($prices->usd('POL'))->toBeNull()
        ->and($prices->usd('SOL'))->toBeNull()
        ->and($prices->usd('BTC'))->toBeNull();
});

it('does not keep a failed answer, so the next lookup asks again, and never logs the key', function (): void {
    $log = Log::spy();
    $now = now()->toIso8601ZuluString();
    Http::fake(['prices.test/*' => Http::sequence()
        ->push(['error' => ['message' => 'busy']], 503)
        ->push(alchemyPrices(['ETH' => ['1530.83', $now]]))]);

    $prices = app(NativeTokenUsdPrices::class);

    expect($prices->usd('ETH'))->toBeNull()
        ->and($prices->usd('ETH'))->toBe('1530.8300000000');

    Http::assertSentCount(2);
    $log->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => ! str_contains($message . json_encode($context), 'test-price-key'));
});

it('returns null when the request itself fails', function (): void {
    Http::fake(fn () => throw new Illuminate\Http\Client\ConnectionException('timed out https://prices.test/prices/v1/test-price-key/x'));
    $log = Log::spy();

    expect(app(NativeTokenUsdPrices::class)->usd('ETH'))->toBeNull();

    $log->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => ! str_contains($message . json_encode($context), 'test-price-key'));
});

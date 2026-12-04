<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Market USD prices of crypto tokens from Alchemy's Prices API: the tokens
 * the platform pays sponsored gas in (ETH on Base and Arbitrum, POL on
 * Polygon, SOL on Solana), plus BTC, USDC and USDT for the exchange rate
 * service (AlchemyPriceProvider).
 *
 * The general exchange-rate service is not used for this: in production it
 * answers from the demo mock provider (ETH fixed at 3000 USD, no POL or SOL).
 *
 * One request fetches all the prices and the answer is kept for ten
 * minutes. A failed answer is not kept, a price older than an hour is
 * ignored, and every failure returns null, so cost tracking never blocks a
 * confirmation. The API key is part of the URL and is never logged.
 */
class NativeTokenUsdPrices
{
    /** @var list<string> */
    public const array SYMBOLS = ['ETH', 'POL', 'SOL', 'BTC', 'USDC', 'USDT'];

    private const string CACHE_KEY = 'wallet:native-token-usd-prices:v2';

    /**
     * Whether an Alchemy key is set, so prices can be asked for at all.
     */
    public function isConfigured(): bool
    {
        return trim((string) config('wallet.sponsorship.usd_prices.alchemy_api_key', '')) !== '';
    }

    /**
     * The USD price of one whole token, or null when it is not known.
     *
     * @return numeric-string|null
     */
    public function usd(string $symbol): ?string
    {
        $symbol = strtoupper($symbol);

        if (! in_array($symbol, self::SYMBOLS, true)) {
            return null;
        }

        $prices = $this->prices();

        return $prices[$symbol] ?? null;
    }

    /**
     * @return array<string, numeric-string>
     */
    private function prices(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached)) {
            /** @var array<string, numeric-string> $cached */
            return $cached;
        }

        $prices = $this->fetch();

        if ($prices !== []) {
            Cache::put(self::CACHE_KEY, $prices, now()->addSeconds($this->cacheSeconds()));
        }

        return $prices;
    }

    /**
     * @return array<string, numeric-string>
     */
    private function fetch(): array
    {
        $key = trim((string) config('wallet.sponsorship.usd_prices.alchemy_api_key', ''));

        if ($key === '') {
            return [];
        }

        $base = rtrim(
            (string) config('wallet.sponsorship.usd_prices.base_url', 'https://api.g.alchemy.com/prices/v1'),
            '/'
        );
        $query = implode('&', array_map(fn (string $s): string => 'symbols=' . $s, self::SYMBOLS));

        try {
            $url = $base . '/' . rawurlencode($key) . '/tokens/by-symbol?' . $query;
            $response = Http::acceptJson()->timeout(5)->get($url);
        } catch (Throwable $e) {
            Log::warning('Native token USD prices: request failed', ['error_class' => $e::class]);

            return [];
        }

        if (! $response->successful()) {
            Log::warning('Native token USD prices: Alchemy answered with an error', ['status' => $response->status()]);

            return [];
        }

        $data = $response->json('data');

        return is_array($data) ? $this->parse($data) : [];
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<string, numeric-string>
     */
    private function parse(array $data): array
    {
        $oldest = now()->subSeconds($this->maxAgeSeconds());
        $prices = [];

        foreach ($data as $token) {
            if (! is_array($token) || ! is_string($token['symbol'] ?? null) || ! is_array($token['prices'] ?? null)) {
                continue;
            }

            $symbol = strtoupper($token['symbol']);

            if (! in_array($symbol, self::SYMBOLS, true)) {
                continue;
            }

            foreach ($token['prices'] as $price) {
                if (! is_array($price) || strtolower((string) ($price['currency'] ?? '')) !== 'usd') {
                    continue;
                }

                $value = $price['value'] ?? null;

                if (! is_string($value) || ! is_numeric($value) || bccomp($value, '0', 10) <= 0) {
                    continue;
                }

                try {
                    $updated = CarbonImmutable::parse((string) ($price['lastUpdatedAt'] ?? ''));
                } catch (Throwable) {
                    continue;
                }

                if ($updated->lessThan($oldest)) {
                    continue;
                }

                $prices[$symbol] = bcadd($value, '0', 10);
            }
        }

        return $prices;
    }

    private function cacheSeconds(): int
    {
        return max(60, (int) config('wallet.sponsorship.usd_prices.cache_seconds', 600));
    }

    private function maxAgeSeconds(): int
    {
        return max(60, (int) config('wallet.sponsorship.usd_prices.max_age_seconds', 3600));
    }
}

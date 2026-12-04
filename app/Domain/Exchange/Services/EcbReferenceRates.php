<?php

declare(strict_types=1);

namespace App\Domain\Exchange\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use SimpleXMLElement;
use Throwable;

/**
 * The European Central Bank's euro foreign exchange reference rates.
 *
 * The daily file lists how many units of about 30 currencies one euro buys.
 * Any pair of those currencies is converted through the euro. The file is
 * kept for an hour, a failed answer is not kept, and a file older than a
 * week (holidays included) is ignored.
 */
class EcbReferenceRates
{
    private const string CACHE_KEY = 'exchange:ecb-reference-rates:v1';

    private const string NAMESPACE = 'http://www.ecb.int/vocabulary/2002-08-01/eurofxref';

    /**
     * Currencies the ECB publishes, plus the euro itself.
     *
     * @var list<string>
     */
    public const array CURRENCIES = [
        'EUR', 'USD', 'JPY', 'CZK', 'DKK', 'GBP', 'HUF', 'PLN', 'RON', 'SEK', 'CHF', 'ISK', 'NOK', 'TRY',
        'AUD', 'BRL', 'CAD', 'CNY', 'HKD', 'IDR', 'ILS', 'INR', 'KRW', 'MXN', 'MYR', 'NZD', 'PHP', 'SGD',
        'THB', 'ZAR',
    ];

    /**
     * How many units of $to one unit of $from buys, or null when unknown.
     *
     * @return numeric-string|null
     */
    public function rate(string $from, string $to): ?string
    {
        $from = strtoupper($from);
        $to = strtoupper($to);

        if ($from === $to) {
            return in_array($from, self::CURRENCIES, true) ? '1.0000000000' : null;
        }

        $perEuro = $this->perEuro();

        if (! isset($perEuro[$from], $perEuro[$to])) {
            return null;
        }

        return bcdiv($perEuro[$to], $perEuro[$from], 10);
    }

    /**
     * @return array<string, numeric-string> currency => units per one euro
     */
    private function perEuro(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached)) {
            /** @var array<string, numeric-string> $cached */
            return $cached;
        }

        $rates = $this->fetch();

        if ($rates !== []) {
            Cache::put(self::CACHE_KEY, $rates, now()->addHour());
        }

        return $rates;
    }

    /**
     * @return array<string, numeric-string>
     */
    private function fetch(): array
    {
        $url = (string) config('exchange.providers.ecb.url', 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml');

        try {
            $response = Http::timeout(10)->get($url);
        } catch (Throwable $e) {
            Log::warning('ECB reference rates: request failed', ['error_class' => $e::class]);

            return [];
        }

        if (! $response->successful()) {
            Log::warning('ECB reference rates: the ECB answered with an error', ['status' => $response->status()]);

            return [];
        }

        return $this->parse($response->body());
    }

    /**
     * @return array<string, numeric-string>
     */
    private function parse(string $body): array
    {
        $previous = libxml_use_internal_errors(true);

        try {
            // LIBXML_NONET: never load anything from the network (XXE).
            $xml = new SimpleXMLElement($body, LIBXML_NONET);
        } catch (Throwable) {
            Log::warning('ECB reference rates: the file is not valid XML');

            return [];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $day = $xml->children(self::NAMESPACE)->Cube->Cube ?? null;

        if (! $day instanceof SimpleXMLElement) {
            return [];
        }

        try {
            $date = CarbonImmutable::parse((string) $day->attributes()['time']);
        } catch (Throwable) {
            return [];
        }

        if ($date->lessThan(now()->subDays(7)->startOfDay())) {
            Log::warning('ECB reference rates: the file is older than a week', ['date' => $date->toDateString()]);

            return [];
        }

        $rates = ['EUR' => '1'];

        foreach ($day->Cube as $cube) {
            // Attributes carry no namespace, so read them through attributes().
            $attributes = $cube->attributes();
            $currency = strtoupper((string) $attributes['currency']);
            $rate = (string) $attributes['rate'];

            if (in_array($currency, self::CURRENCIES, true) && is_numeric($rate) && bccomp($rate, '0', 10) > 0) {
                $rates[$currency] = bcadd($rate, '0', 10);
            }
        }

        return count($rates) > 1 ? $rates : [];
    }
}

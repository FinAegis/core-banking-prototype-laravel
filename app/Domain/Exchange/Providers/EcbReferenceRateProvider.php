<?php

declare(strict_types=1);

namespace App\Domain\Exchange\Providers;

use App\Domain\Exchange\Contracts\IExchangeRateProvider;
use App\Domain\Exchange\Exceptions\RateProviderException;
use App\Domain\Exchange\Services\EcbReferenceRates;
use App\Domain\Exchange\ValueObjects\ExchangeRateQuote;
use App\Domain\Exchange\ValueObjects\RateProviderCapabilities;

/**
 * Fiat rates from the European Central Bank's daily reference rates.
 * Reference rates have no bid or ask, so both equal the rate.
 */
class EcbReferenceRateProvider implements IExchangeRateProvider
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly EcbReferenceRates $rates,
        private readonly array $config = [],
    ) {
    }

    public function getName(): string
    {
        return 'ecb';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function getRate(string $fromCurrency, string $toCurrency): ExchangeRateQuote
    {
        $rate = $this->rates->rate($fromCurrency, $toCurrency);

        if ($rate === null) {
            throw new RateProviderException("The ECB has no reference rate for {$fromCurrency}/{$toCurrency}");
        }

        $value = (float) $rate;

        return new ExchangeRateQuote(
            fromCurrency: strtoupper($fromCurrency),
            toCurrency: strtoupper($toCurrency),
            rate: $value,
            bid: $value,
            ask: $value,
            provider: $this->getName(),
            timestamp: now(),
            metadata: ['source' => 'ecb_reference_rates'],
        );
    }

    public function getRates(array $pairs): array
    {
        $quotes = [];

        foreach ($pairs as $pair) {
            [$from, $to] = array_pad(explode('/', $pair, 2), 2, '');

            if ($this->supportsPair($from, $to)) {
                try {
                    $quotes[$pair] = $this->getRate($from, $to);
                } catch (RateProviderException) {
                    continue;
                }
            }
        }

        return $quotes;
    }

    public function getAllRatesForBase(string $baseCurrency): array
    {
        $pairs = array_map(
            fn (string $code): string => strtoupper($baseCurrency) . '/' . $code,
            array_values(array_diff(EcbReferenceRates::CURRENCIES, [strtoupper($baseCurrency)])),
        );

        return $this->getRates($pairs);
    }

    public function getCapabilities(): RateProviderCapabilities
    {
        return new RateProviderCapabilities(
            supportsRealtime: false,
            supportsBulkQueries: true,
            requiresAuthentication: false,
            supportedAssetTypes: ['fiat'],
        );
    }

    public function getSupportedCurrencies(): array
    {
        return EcbReferenceRates::CURRENCIES;
    }

    public function supportsPair(string $fromCurrency, string $toCurrency): bool
    {
        return in_array(strtoupper($fromCurrency), EcbReferenceRates::CURRENCIES, true)
            && in_array(strtoupper($toCurrency), EcbReferenceRates::CURRENCIES, true);
    }

    public function getPriority(): int
    {
        return (int) ($this->config['priority'] ?? 60);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Exchange\Providers;

use App\Domain\Exchange\Contracts\IExchangeRateProvider;
use App\Domain\Exchange\Exceptions\RateProviderException;
use App\Domain\Exchange\Services\EcbReferenceRates;
use App\Domain\Exchange\ValueObjects\ExchangeRateQuote;
use App\Domain\Exchange\ValueObjects\RateProviderCapabilities;
use App\Domain\Wallet\Services\NativeTokenUsdPrices;

/**
 * Crypto rates from Alchemy's market prices (in USD). A rate between a
 * token and another currency goes through USD, using the ECB reference
 * rate for USD to that currency. MATIC is read as POL, its new name.
 */
class AlchemyPriceProvider implements IExchangeRateProvider
{
    /** @var list<string> */
    private const array CRYPTO = ['BTC', 'ETH', 'POL', 'MATIC', 'SOL', 'USDC', 'USDT'];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly NativeTokenUsdPrices $prices,
        private readonly EcbReferenceRates $ecb,
        private readonly array $config = [],
    ) {
    }

    public function getName(): string
    {
        return 'alchemy';
    }

    public function isAvailable(): bool
    {
        return $this->prices->isConfigured();
    }

    public function getRate(string $fromCurrency, string $toCurrency): ExchangeRateQuote
    {
        $from = $this->usdPerUnit($fromCurrency);
        $to = $this->usdPerUnit($toCurrency);

        if ($from === null || $to === null) {
            throw new RateProviderException("No market price for {$fromCurrency}/{$toCurrency}");
        }

        $value = (float) bcdiv($from, $to, 12);

        return new ExchangeRateQuote(
            fromCurrency: strtoupper($fromCurrency),
            toCurrency: strtoupper($toCurrency),
            rate: $value,
            bid: $value,
            ask: $value,
            provider: $this->getName(),
            timestamp: now(),
            metadata: ['source' => 'alchemy_prices'],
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
            array_values(array_diff($this->getSupportedCurrencies(), [strtoupper($baseCurrency)])),
        );

        return $this->getRates($pairs);
    }

    public function getCapabilities(): RateProviderCapabilities
    {
        return new RateProviderCapabilities(
            supportsRealtime: true,
            supportsBulkQueries: true,
            requiresAuthentication: true,
            supportedAssetTypes: ['crypto'],
        );
    }

    public function getSupportedCurrencies(): array
    {
        return array_values(array_unique([...self::CRYPTO, ...EcbReferenceRates::CURRENCIES]));
    }

    public function supportsPair(string $fromCurrency, string $toCurrency): bool
    {
        $from = strtoupper($fromCurrency);
        $to = strtoupper($toCurrency);
        $known = $this->getSupportedCurrencies();

        return (in_array($from, self::CRYPTO, true) || in_array($to, self::CRYPTO, true))
            && in_array($from, $known, true)
            && in_array($to, $known, true);
    }

    public function getPriority(): int
    {
        return (int) ($this->config['priority'] ?? 70);
    }

    /**
     * @return numeric-string|null
     */
    private function usdPerUnit(string $code): ?string
    {
        $code = strtoupper($code);

        if ($code === 'USD') {
            return '1';
        }

        if (in_array($code, self::CRYPTO, true)) {
            return $this->prices->usd($code === 'MATIC' ? 'POL' : $code);
        }

        return $this->ecb->rate($code, 'USD');
    }
}

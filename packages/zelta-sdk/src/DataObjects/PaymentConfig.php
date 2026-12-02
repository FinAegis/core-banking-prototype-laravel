<?php

declare(strict_types=1);

namespace Zelta\DataObjects;

/**
 * Configuration DTO for the Zelta client.
 *
 * Automatic payment is off by default. To turn it on, set a ceiling for the
 * protocol you pay with:
 *  - maxAmountPerPayment: x402, in the asset's atomic units (a whole-number
 *    string; for USDC, 1000000 is 1 USDC);
 *  - maxAmountCentsPerPayment: MPP, in the currency's minor units (cents).
 * A protocol without its own ceiling pays nothing. allowedAssets is required
 * with autoPay, because a ceiling in atomic units means nothing without the
 * token: x402 asset contracts or mints, MPP currency codes. allowedNetworks
 * (x402 CAIP-2 networks or MPP rails) and allowedPayTo (x402 recipients or
 * the MPP realm) narrow it further; null allows any. A signed x402
 * authorization is valid for at most maxPaymentValiditySeconds.
 */
final readonly class PaymentConfig
{
    /**
     * @param list<string>|null $allowedNetworks
     * @param list<string>|null $allowedPayTo
     * @param list<string>|null $allowedAssets
     */
    public function __construct(
        public string $baseUrl,
        public ?string $apiKey = null,
        public ?string $preferredNetwork = null,
        public bool $autoPay = false,
        public int $timeoutSeconds = 30,
        public ?string $maxAmountPerPayment = null,
        public ?int $maxAmountCentsPerPayment = null,
        public ?array $allowedNetworks = null,
        public ?array $allowedPayTo = null,
        public ?array $allowedAssets = null,
        public int $maxPaymentValiditySeconds = 300,
    ) {
    }

    public function policy(): PaymentPolicy
    {
        return new PaymentPolicy(
            maxAmountPerPayment: $this->maxAmountPerPayment,
            maxAmountCentsPerPayment: $this->maxAmountCentsPerPayment,
            allowedNetworks: $this->allowedNetworks,
            allowedPayTo: $this->allowedPayTo,
            allowedAssets: $this->allowedAssets,
            maxValiditySeconds: $this->maxPaymentValiditySeconds,
        );
    }
}

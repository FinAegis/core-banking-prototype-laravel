<?php

declare(strict_types=1);

namespace Zelta\DataObjects;

use InvalidArgumentException;

/**
 * The limits an automatic payment must fit before anything is signed.
 *
 * Amounts are whole numbers in the smallest unit and are compared as digit
 * strings, never as floats, so very large values compare exactly.
 */
final readonly class PaymentPolicy
{
    public const X402 = 'x402';

    public const MPP = 'mpp';

    /**
     * @param list<string>|null $allowedNetworks
     * @param list<string>|null $allowedPayTo
     * @param list<string>|null $allowedAssets
     */
    public function __construct(
        public ?string $maxAmountPerPayment = null,
        public ?int $maxAmountCentsPerPayment = null,
        public ?array $allowedNetworks = null,
        public ?array $allowedPayTo = null,
        public ?array $allowedAssets = null,
        public int $maxValiditySeconds = 300,
    ) {
        if ($maxAmountPerPayment !== null && ! self::isWholeNumber($maxAmountPerPayment)) {
            throw new InvalidArgumentException('maxAmountPerPayment must be a whole number of atomic units, for example "1000000" for 1 USDC.');
        }

        if ($maxAmountCentsPerPayment !== null && $maxAmountCentsPerPayment < 0) {
            throw new InvalidArgumentException('maxAmountCentsPerPayment must not be negative.');
        }

        if ($maxValiditySeconds < 1) {
            throw new InvalidArgumentException('maxPaymentValiditySeconds must be at least 1.');
        }
    }

    public function hasCeiling(): bool
    {
        return $this->maxAmountPerPayment !== null || $this->maxAmountCentsPerPayment !== null;
    }

    /**
     * Why this payment is not allowed, or null when it is.
     *
     * @param self::X402|self::MPP $protocol
     */
    public function violation(string $protocol, string $amount, string $network, string $payTo, string $asset = ''): ?string
    {
        $ceiling = $protocol === self::MPP
            ? ($this->maxAmountCentsPerPayment === null ? null : (string) $this->maxAmountCentsPerPayment)
            : $this->maxAmountPerPayment;

        if ($ceiling === null) {
            return 'no_ceiling';
        }

        if (! self::isWholeNumber($amount)) {
            return 'amount_invalid';
        }

        if (self::compare($amount, $ceiling) > 0) {
            return 'amount_above_ceiling';
        }

        if ($this->allowedAssets === null || ! self::listed($this->allowedAssets, $asset)) {
            return 'asset_not_allowed';
        }

        if ($this->allowedNetworks !== null && ! in_array($network, $this->allowedNetworks, true)) {
            return 'network_not_allowed';
        }

        if ($this->allowedPayTo !== null && ! $this->payToAllowed($payTo)) {
            return 'pay_to_not_allowed';
        }

        return null;
    }

    /**
     * A signed authorization's validity: what the server asks, never more
     * than the configured maximum.
     */
    public function validitySeconds(int $requested): int
    {
        return max(1, min($requested, $this->maxValiditySeconds));
    }

    private function payToAllowed(string $payTo): bool
    {
        return self::listed($this->allowedPayTo ?? [], $payTo);
    }

    /**
     * EVM addresses (0x…) and currency codes compare without letter case;
     * anything else (Solana addresses, mints, a realm) must match exactly.
     *
     * @param list<string> $list
     */
    private static function listed(array $list, string $value): bool
    {
        if ($value === '') {
            return false;
        }

        $caseless = str_starts_with($value, '0x') || preg_match('/^[A-Za-z]{3}$/', $value) === 1;
        foreach ($list as $allowed) {
            if ($caseless ? strcasecmp($allowed, $value) === 0 : $allowed === $value) {
                return true;
            }
        }

        return false;
    }

    private static function isWholeNumber(string $value): bool
    {
        return $value !== '' && ctype_digit($value);
    }

    private static function compare(string $a, string $b): int
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');

        return strlen($a) <=> strlen($b) ?: strcmp($a, $b) <=> 0;
    }
}

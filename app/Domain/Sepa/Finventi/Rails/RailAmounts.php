<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi\Rails;

/**
 * Turns a decimal amount string into minor units with bcmath, never with
 * floats.
 */
final class RailAmounts
{
    /**
     * The amount in minor units of a currency with $decimals fraction
     * digits: more than zero and with no more decimals than the currency
     * has. Null when the amount is not valid.
     */
    public static function minorUnits(string $amount, int $decimals): ?int
    {
        $amount = trim($amount);
        $pattern = $decimals > 0 ? '/^\d{1,12}(\.\d{1,' . $decimals . '})?$/' : '/^\d{1,12}$/';
        if (preg_match($pattern, $amount) !== 1 || ! is_numeric($amount)) {
            return null;
        }

        $minor = bcmul($amount, bcpow('10', (string) $decimals, 0), 0);
        if (bccomp($minor, '0', 0) <= 0 || bccomp($minor, (string) PHP_INT_MAX, 0) > 0) {
            return null;
        }

        return (int) $minor;
    }
}

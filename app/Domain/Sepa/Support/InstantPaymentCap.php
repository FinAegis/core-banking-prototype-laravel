<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Support;

use Illuminate\Support\Facades\Log;

/**
 * Our own cap for one SEPA Instant payment (sepa.instant.max_amount). The
 * scheme has no maximum since the 2025 rulebook, so an empty setting means
 * no cap. The setting is read here only, so that sending and rail routing
 * always agree.
 *
 * A setting that is not a plain euro amount (digits, at most two decimals)
 * refuses every instant payment, so a typo never lifts the cap. The amounts
 * are compared with bcmath.
 */
final class InstantPaymentCap
{
    /**
     * The cap in cents, or null when none is set. Zero when the setting is
     * not an amount.
     */
    public static function cents(): ?int
    {
        $cap = trim((string) config('sepa.instant.max_amount', ''));
        if ($cap === '') {
            return null;
        }

        if (! self::isAmount($cap)) {
            Log::warning('SEPA: SEPA_INSTANT_MAX_AMOUNT is not an amount, so instant payments are refused.');

            return 0;
        }
        /** @var numeric-string $plainCap */
        $plainCap = $cap;

        return (int) bcmul($plainCap, '100', 0);
    }

    /**
     * Whether an instant payment of this euro amount stays within the cap.
     * An amount that is not a plain euro amount never does.
     */
    public static function allows(string $amount): bool
    {
        $cap = self::cents();
        if ($cap === null) {
            return true;
        }

        $amount = trim($amount);
        if (preg_match('/^\d{1,15}(\.\d+)?$/', $amount) !== 1) {
            return false;
        }
        /** @var numeric-string $plainAmount */
        $plainAmount = $amount;

        return bccomp(bcmul($plainAmount, '100', 2), (string) $cap, 2) <= 0;
    }

    private static function isAmount(string $value): bool
    {
        return preg_match('/^\d{1,9}(\.\d{1,2})?$/', $value) === 1;
    }
}

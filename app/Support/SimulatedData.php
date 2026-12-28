<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\SimulatedInProductionException;

/**
 * Keeps made-up answers of reference integrations out of production.
 *
 * Outside production these integrations always answer with simulated data, and
 * the API says so with "simulated": true. In production they refuse instead.
 */
final class SimulatedData
{
    /**
     * Call before a simulated answer is returned.
     *
     * @throws SimulatedInProductionException
     */
    public static function refuseInProduction(string $feature): void
    {
        if (! self::isServed()) {
            throw SimulatedInProductionException::for($feature);
        }
    }

    /** True when this environment answers with simulated data. */
    public static function isServed(): bool
    {
        return ! app()->environment('production');
    }
}

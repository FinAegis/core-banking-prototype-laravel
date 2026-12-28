<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when only made-up data is available and the platform runs in production.
 */
class SimulatedInProductionException extends RuntimeException
{
    public static function for(string $feature): self
    {
        return new self("{$feature} is not available: no live connection is set up, and simulated data is not served in production.");
    }
}

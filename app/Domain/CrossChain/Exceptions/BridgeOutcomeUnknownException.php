<?php

declare(strict_types=1);

namespace App\Domain\CrossChain\Exceptions;

use RuntimeException;

/**
 * The bridge service may or may not have accepted the transfer. Repeating it
 * could move the money twice.
 */
class BridgeOutcomeUnknownException extends RuntimeException
{
    public static function for(string $service): self
    {
        return new self(
            "{$service} did not confirm whether it accepted the transfer. Check with the service before you repeat it."
        );
    }
}

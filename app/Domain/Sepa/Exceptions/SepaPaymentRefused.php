<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Exceptions;

use RuntimeException;

/**
 * A payment was refused before any money moved. errorCode is a key of
 * config/error_codes.php; context is added to the error response.
 */
final class SepaPaymentRefused extends RuntimeException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(public readonly string $errorCode, public readonly array $context = [])
    {
        parent::__construct((string) config("error_codes.{$errorCode}.description", $errorCode));
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Exceptions;

use RuntimeException;

/**
 * A payment was refused before any money moved. errorCode is a key of
 * config/error_codes.php.
 */
final class SepaPaymentRefused extends RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct((string) config("error_codes.{$errorCode}.description", $errorCode));
    }
}

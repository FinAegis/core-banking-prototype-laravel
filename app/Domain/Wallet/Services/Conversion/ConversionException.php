<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services\Conversion;

use RuntimeException;

/**
 * A conversion that cannot be prepared, with the API code and status.
 */
final class ConversionException extends RuntimeException
{
    private function __construct(string $message, public readonly string $errorCode, public readonly int $status)
    {
        parent::__construct($message);
    }

    public static function notFound(): self
    {
        return new self('There is nothing to convert.', 'CONVERSION_NOT_FOUND', 404);
    }

    public static function changed(): self
    {
        return new self('The balance changed. Load the conversions again.', 'CONVERSION_CHANGED', 409);
    }

    public static function priceTooLow(): self
    {
        return new self('The conversion price is too low right now. Try again later.', 'CONVERSION_PRICE_TOO_LOW', 422);
    }

    public static function invalidPermit(): self
    {
        return new self('The permit signature or its deadline is not valid.', 'INVALID_PERMIT', 422);
    }
}

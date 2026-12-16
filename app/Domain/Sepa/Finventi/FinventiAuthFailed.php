<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use RuntimeException;
use Throwable;

/**
 * No Finventi token could be had: the credentials are missing or refused,
 * or the auth server did not answer. Nothing reached the payment API.
 *
 * Temporary means the auth server could not be reached, failed or was too
 * busy, so a later attempt may work. Otherwise the credentials themselves
 * are missing or refused, which needs an operator.
 */
final class FinventiAuthFailed extends RuntimeException
{
    public function __construct(string $message, int $code = 0, ?Throwable $previous = null, public readonly bool $temporary = false)
    {
        parent::__construct($message, $code, $previous);
    }

    public static function temporary(string $message, ?Throwable $previous = null): self
    {
        return new self($message, 0, $previous, true);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use RuntimeException;

/**
 * Stops a run of the payee check list. Refused means Finventi refused our
 * credentials, which needs an operator; otherwise the service could not be
 * reached and a later run simply goes on.
 */
final class FinventiVopStopped extends RuntimeException
{
    public function __construct(string $message, public readonly bool $refused)
    {
        parent::__construct($message);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use RuntimeException;

/**
 * No Finventi token could be had: the credentials are missing or refused,
 * or the auth server did not answer. Nothing reached the payment API.
 */
final class FinventiAuthFailed extends RuntimeException
{
}

<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use RuntimeException;

/**
 * Finventi refused to register another account because the free account
 * limit of its Accounts API is reached. Registering stops until the
 * operator has agreed the paid add-on with Finventi.
 */
final class FinventiAccountLimitReached extends RuntimeException
{
}

<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Exceptions;

use RuntimeException;

/**
 * A Solana send needs a new token account for the receiver, which the
 * sponsor pays for (rent the receiver can later reclaim), and today's
 * allowance for such accounts is used up.
 */
final class NewReceiverLimitException extends RuntimeException
{
}

<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Exceptions;

use RuntimeException;

/**
 * The gas price for a sponsored send is at or above WALLET_MAX_FEE_PER_GAS_GWEI.
 * The provider answered; the price is refused, so this is no outage.
 */
final class GasPriceAboveCeilingException extends RuntimeException
{
}

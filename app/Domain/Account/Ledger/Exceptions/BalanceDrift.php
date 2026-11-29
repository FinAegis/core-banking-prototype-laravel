<?php

declare(strict_types=1);

namespace App\Domain\Account\Ledger\Exceptions;

use Workflow\Exceptions\NonRetryableException;

/**
 * The account_balances row no longer matches the account stream (it holds
 * less than the stream says, or it is missing), so the projection of a
 * posting could not be applied. Nothing was booked. This is a ledger fault
 * for an operator (ledger:verify-balances, then an align or a correction),
 * not something a retry can fix, so a workflow activity fails at once
 * instead of running whenever the row is repaired.
 */
final class BalanceDrift extends NonRetryableException
{
}

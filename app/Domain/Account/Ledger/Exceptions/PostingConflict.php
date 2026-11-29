<?php

declare(strict_types=1);

namespace App\Domain\Account\Ledger\Exceptions;

use LogicException;
use Workflow\Exceptions\NonRetryableExceptionContract;

/**
 * The reference was booked before with different money. This is a bug in the
 * caller's reference, not a retry, so nothing is booked and nothing is retried.
 */
final class PostingConflict extends LogicException implements NonRetryableExceptionContract
{
}

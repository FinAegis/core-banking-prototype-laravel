<?php

declare(strict_types=1);

namespace App\Domain\Account\Ledger\Exceptions;

use Workflow\Exceptions\NonRetryableException;

/**
 * A posting that must not be booked: an account is missing or frozen, or the
 * legs are malformed. Nothing was booked, and retrying cannot change that.
 */
final class PostingRefused extends NonRetryableException
{
}

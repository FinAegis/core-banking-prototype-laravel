<?php

declare(strict_types=1);

namespace App\Domain\Account\Ledger\Exceptions;

use Workflow\Exceptions\NonRetryableException;

/**
 * The account's stream does not hold enough of the asset for a debit. Nothing
 * was booked. Retrying cannot change the answer, so an activity fails at once.
 */
final class InsufficientFunds extends NonRetryableException
{
    public function __construct(
        public readonly string $accountUuid,
        public readonly string $assetCode,
        public readonly int $available,
        public readonly int $requested,
    ) {
        parent::__construct("Insufficient balance for asset: {$assetCode}");
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Exceptions;

use RuntimeException;

/**
 * A Solana send needs a new token account for the receiver, and the sponsor
 * will not pay to open it. Opening one costs rent that the receiver can take
 * back by closing the account, so the sponsor opens it only for a send of at
 * least the minimum amount, from an account that is old enough or has a
 * deposit, and never again for a receiver who closed it before. The error
 * code goes to the app as `error.code`.
 */
final class NewReceiverNotSponsoredException extends RuntimeException
{
    public const NEW_RECEIVER_MIN_AMOUNT = 'NEW_RECEIVER_MIN_AMOUNT';

    public const RECEIVER_ACCOUNT_CLOSED = 'RECEIVER_ACCOUNT_CLOSED';

    public const NEW_RECEIVER_NEEDS_DEPOSIT = 'NEW_RECEIVER_NEEDS_DEPOSIT';

    /**
     * @param  numeric-string|null  $minAmount  the smallest amount that would be accepted, when that is the reason
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?string $minAmount = null,
    ) {
        parent::__construct($message);
    }
}

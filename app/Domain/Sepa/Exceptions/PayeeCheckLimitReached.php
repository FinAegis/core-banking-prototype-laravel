<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Exceptions;

use Illuminate\Http\Exceptions\ThrottleRequestsException;

/**
 * The customer used up their payee name checks for the minute or the day,
 * on a check of its own (not on a payment, which gets "not possible"). It
 * renders like Laravel's own throttle answer: 429 with Retry-After.
 */
final class PayeeCheckLimitReached extends ThrottleRequestsException
{
    public function __construct(public readonly int $retryAfter, int $limit)
    {
        parent::__construct('Too Many Attempts.', null, [
            'Retry-After'           => $retryAfter,
            'X-RateLimit-Limit'     => $limit,
            'X-RateLimit-Remaining' => 0,
            'X-RateLimit-Reset'     => now()->addSeconds($retryAfter)->getTimestamp(),
        ]);
    }
}

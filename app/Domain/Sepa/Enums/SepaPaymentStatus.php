<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Enums;

/**
 * Outgoing: pending → submitted → settled | rejected (pending may also be
 * rejected when the message surely never left). Incoming: received →
 * credited | rejected.
 */
enum SepaPaymentStatus: string
{
    case Pending = 'pending';
    case Submitted = 'submitted';
    case Settled = 'settled';
    case Rejected = 'rejected';
    case Received = 'received';
    case Credited = 'credited';

    public function canMoveTo(self $next): bool
    {
        return in_array($next, match ($this) {
            self::Pending   => [self::Submitted, self::Rejected],
            self::Submitted => [self::Settled, self::Rejected],
            self::Received  => [self::Credited, self::Rejected],
            default         => [],
        }, true);
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::Settled, self::Rejected, self::Credited], true);
    }
}

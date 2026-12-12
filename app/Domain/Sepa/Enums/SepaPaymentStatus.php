<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Enums;

/**
 * Outgoing: pending → submitted → settled | rejected (pending may also be
 * rejected when the message surely never left). An ordinary payment to a
 * name on a sanctions list is held (debited, not sent) until an operator
 * sends it (held → submitted) or refuses it (held → rejected, refunded). An instant payment without
 * an answer in time moves submitted → unknown, and from there to settled or
 * rejected once the status inquiry answers. A settled payment can still be
 * returned. Incoming: received → credited | rejected | frozen, and credited →
 * returned when we send the money back after an accepted recall. A payment
 * from a name on a sanctions list is frozen: accepted from the system but
 * kept off the customer's balance until a compliance decision releases it
 * (frozen → credited). EU sanctions rules forbid sending it back.
 */
enum SepaPaymentStatus: string
{
    case Pending = 'pending';
    case Submitted = 'submitted';
    case Settled = 'settled';
    case Rejected = 'rejected';
    case Received = 'received';
    case Credited = 'credited';
    case Unknown = 'unknown';
    case Returned = 'returned';
    case Frozen = 'frozen';
    case Held = 'held';

    public function canMoveTo(self $next): bool
    {
        return in_array($next, match ($this) {
            self::Pending   => [self::Submitted, self::Rejected],
            self::Held      => [self::Submitted, self::Rejected],
            self::Submitted => [self::Settled, self::Rejected, self::Unknown],
            self::Unknown   => [self::Settled, self::Rejected],
            self::Settled   => [self::Returned],
            self::Received  => [self::Credited, self::Rejected, self::Frozen],
            self::Frozen    => [self::Credited],
            self::Credited  => [self::Returned],
            default         => [],
        }, true);
    }

    /**
     * Only rejected and returned are final: a settled or credited payment can
     * still be returned.
     */
    public function isFinal(): bool
    {
        return in_array($this, [self::Rejected, self::Returned], true);
    }
}

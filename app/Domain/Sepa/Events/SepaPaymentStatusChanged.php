<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * A SEPA payment moved from one state to the next. The first event of a
 * stream has no "from" state. It carries no names, IBANs or amounts.
 */
class SepaPaymentStatusChanged extends ShouldBeStored
{
    public function __construct(
        public readonly string $paymentUuid,
        public readonly ?string $from,
        public readonly string $to,
        public readonly ?string $reasonCode,
        public readonly string $occurredAt,
    ) {
    }
}

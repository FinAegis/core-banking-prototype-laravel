<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * An operator asked the receiving bank to send a payment back (camt.056).
 */
class SepaRecallRequested extends ShouldBeStored
{
    public function __construct(
        public readonly string $paymentUuid,
        public readonly string $caseId,
        public readonly string $reasonCode,
        public readonly int $operatorId,
        public readonly string $occurredAt,
    ) {
    }
}

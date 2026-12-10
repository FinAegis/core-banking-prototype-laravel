<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * A recall got its answer: accepted (the money goes back) or refused. For a
 * recall we received, operatorId names the operator who decided.
 */
class SepaRecallAnswered extends ShouldBeStored
{
    public function __construct(
        public readonly string $paymentUuid,
        public readonly string $caseId,
        public readonly string $outcome,
        public readonly ?string $reasonCode,
        public readonly ?int $operatorId,
        public readonly string $occurredAt,
    ) {
    }
}

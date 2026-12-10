<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Aggregates;

use App\Domain\Sepa\Events\SepaPaymentStatusChanged;
use App\Domain\Sepa\Events\SepaRecallAnswered;
use App\Domain\Sepa\Events\SepaRecallRequested;
use App\Domain\Sepa\Repositories\SepaEventRepository;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;
use Spatie\EventSourcing\StoredEvents\Repositories\StoredEventRepository;

/**
 * The event stream of one SEPA payment (aggregate uuid = payment uuid).
 * The sepa_payments row is its read model.
 */
class SepaPaymentAggregate extends AggregateRoot
{
    protected function getStoredEventRepository(): StoredEventRepository
    {
        return app()->make(SepaEventRepository::class);
    }

    public function recordStatusChange(?string $from, string $to, ?string $reasonCode): static
    {
        $this->recordThat(new SepaPaymentStatusChanged(
            paymentUuid: $this->uuid(),
            from: $from,
            to: $to,
            reasonCode: $reasonCode,
            occurredAt: now()->toIso8601String(),
        ));

        return $this;
    }

    public function recordRecallRequested(string $caseId, string $reasonCode, int $operatorId): static
    {
        $this->recordThat(new SepaRecallRequested($this->uuid(), $caseId, $reasonCode, $operatorId, now()->toIso8601String()));

        return $this;
    }

    public function recordRecallAnswered(string $caseId, string $outcome, ?string $reasonCode, ?int $operatorId): static
    {
        $this->recordThat(new SepaRecallAnswered($this->uuid(), $caseId, $outcome, $reasonCode, $operatorId, now()->toIso8601String()));

        return $this;
    }
}

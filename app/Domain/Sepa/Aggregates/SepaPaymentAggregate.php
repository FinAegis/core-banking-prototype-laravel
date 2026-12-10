<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Aggregates;

use App\Domain\Sepa\Events\SepaPaymentStatusChanged;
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
}

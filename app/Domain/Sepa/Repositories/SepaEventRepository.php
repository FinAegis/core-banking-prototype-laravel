<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Repositories;

use App\Domain\Sepa\Models\SepaEvent;
use Spatie\EventSourcing\AggregateRoots\Exceptions\InvalidEloquentStoredEventModel;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Spatie\EventSourcing\StoredEvents\Repositories\EloquentStoredEventRepository;

class SepaEventRepository extends EloquentStoredEventRepository
{
    public function __construct(
        protected string $storedEventModel = SepaEvent::class
    ) {
        if (! new $this->storedEventModel() instanceof EloquentStoredEvent) {
            throw new InvalidEloquentStoredEventModel("The class {$this->storedEventModel} must extend EloquentStoredEvent");
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;

/**
 * Stored event of the SEPA payment streams. It lives on the default
 * connection, next to sepa_payments, so a state change and its event are
 * written in one transaction.
 */
class SepaEvent extends EloquentStoredEvent
{
    public $table = 'sepa_events';
}

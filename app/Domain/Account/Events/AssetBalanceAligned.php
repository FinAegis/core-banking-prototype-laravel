<?php

declare(strict_types=1);

namespace App\Domain\Account\Events;

use App\Values\EventQueues;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * Brings an account's event stream in line with a balance that was recorded
 * outside it. The stream counts the delta; account_balances already holds the
 * money, so no projector applies this event.
 */
class AssetBalanceAligned extends ShouldBeStored
{
    public string $queue = EventQueues::TRANSACTIONS->value;

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public readonly string $assetCode,
        public readonly int $delta,
        public readonly array $metadata = [],
    ) {
    }
}

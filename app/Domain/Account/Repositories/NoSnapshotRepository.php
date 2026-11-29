<?php

declare(strict_types=1);

namespace App\Domain\Account\Repositories;

use Spatie\EventSourcing\Snapshots\Snapshot;
use Spatie\EventSourcing\Snapshots\SnapshotRepository;

/**
 * Snapshots are off for the account stream (AssetTransactionAggregate).
 *
 * The stream is the truth for every balance, and it shares its uuid with
 * the legacy TransactionAggregate, whose snapshots (SnapshotTransactionsReactor)
 * live in the same table and hold none of the per-asset balances. Loading
 * such a snapshot reset the balances to zero. The stream is therefore always
 * rebuilt from its events, and a snapshot of it is never stored.
 */
final class NoSnapshotRepository implements SnapshotRepository
{
    public function retrieve(string $aggregateUuid): ?Snapshot
    {
        return null;
    }

    public function persist(Snapshot $snapshot): Snapshot
    {
        return $snapshot;
    }
}

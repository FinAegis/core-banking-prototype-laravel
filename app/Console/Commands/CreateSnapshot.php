<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Account\Aggregates\LedgerAggregate;
use App\Domain\Account\Aggregates\TransactionAggregate;
use App\Domain\Account\Aggregates\TransferAggregate;
use App\Domain\Account\Models\Ledger;
use App\Domain\Account\Models\Transaction;
use App\Domain\Account\Models\Transfer;
use Illuminate\Console\Command;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;

class CreateSnapshot extends Command
{
    /**
     * The streams of each type live in their own table. A stream gets a
     * snapshot when it has at least this many events.
     *
     * @var array<string, array{aggregate: class-string<AggregateRoot>, events: class-string<EloquentStoredEvent>, only: list<string>, threshold: int}>
     */
    private const array TYPES = [
        // The balances themselves come from the asset events of the same stream,
        // and those are always replayed in full (see NoSnapshotRepository).
        'transaction' => [
            'aggregate' => TransactionAggregate::class,
            'events'    => Transaction::class,
            'only'      => ['money_added', 'money_subtracted'],
            'threshold' => 100,
        ],
        'transfer' => ['aggregate' => TransferAggregate::class, 'events' => Transfer::class, 'only' => ['money_transferred'], 'threshold' => 50],
        'ledger'   => ['aggregate' => LedgerAggregate::class, 'events' => Ledger::class, 'only' => [], 'threshold' => 50],
    ];

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'snapshot:create
                            {--type=all : The type of snapshot to create (transaction, transfer, ledger, all)}
                            {--account= : Specific account UUID to snapshot}
                            {--force : Force snapshot creation even if below threshold}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create snapshots for aggregates to improve performance';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $type = (string) ($this->option('type') ?? 'all');

        if ($type !== 'all' && ! isset(self::TYPES[$type])) {
            $this->error("Unknown snapshot type '{$type}'. Use transaction, transfer, ledger or all.");

            return Command::FAILURE;
        }

        $this->info('Starting snapshot creation process...');

        foreach ($type === 'all' ? array_keys(self::TYPES) : [$type] as $name) {
            $this->createSnapshots($name);
        }

        $this->info('Snapshot creation completed successfully!');

        return Command::SUCCESS;
    }

    private function createSnapshots(string $type): void
    {
        ['aggregate' => $aggregate, 'events' => $events, 'only' => $only, 'threshold' => $threshold] = self::TYPES[$type];
        $accountUuid = $this->option('account');

        $this->info("Creating {$type} snapshots...");

        $uuids = $events::query()
            ->toBase()
            ->whereNotNull('aggregate_uuid')
            ->when($only !== [], fn ($query) => $query->whereIn('event_class', $only))
            ->when($accountUuid, fn ($query) => $query->where('aggregate_uuid', $accountUuid))
            ->groupBy('aggregate_uuid')
            ->havingRaw('COUNT(*) >= ?', [$this->option('force') ? 1 : $threshold])
            ->pluck('aggregate_uuid');

        foreach ($uuids as $uuid) {
            $aggregate::retrieve((string) $uuid)->snapshot();
        }

        $this->info("Created {$uuids->count()} {$type} snapshots.");
    }
}

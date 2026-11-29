<?php

declare(strict_types=1);

namespace App\Domain\Account\Ledger;

use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Account\Models\Transaction;
use App\Domain\Asset\Events\AssetTransactionCreated;
use App\Domain\Asset\Events\AssetTransferCompleted;
use App\Domain\Asset\Projectors\AssetTransactionProjector;
use App\Domain\Asset\Projectors\AssetTransferProjector;
use App\Domain\Asset\Services\AssetTransactionBooking;
use App\Domain\Asset\Services\AssetTransferBooking;
use App\Domain\Shared\EventSourcing\AppliedStoredEvents;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;

/**
 * Compares every account's stream (the truth) with its account_balances rows,
 * and finds old asset records that never moved money. Read-only; used by
 * ledger:verify-balances and ledger:align-balances.
 */
final class BalanceComparison
{
    /**
     * Every account and asset whose stream balance differs from its row (a
     * missing row counts as 0, and so does an asset the stream never saw).
     *
     * @return list<array{account_uuid: string, asset_code: string, stream: int, row: int, stream_version: int}>
     */
    public function differences(): array
    {
        /** @var array<string, array<string, int>> $rows */
        $rows = [];
        AccountBalance::query()->orderBy('account_uuid')->get(['account_uuid', 'asset_code', 'balance'])
            ->each(function (AccountBalance $row) use (&$rows): void {
                $rows[(string) $row->account_uuid][(string) $row->asset_code] = (int) $row->balance;
            });

        /** @var list<string> $streams */
        $streams = Transaction::query()->distinct()->pluck('aggregate_uuid')->map(fn ($uuid): string => (string) $uuid)->all();

        $accounts = array_unique(array_merge(array_keys($rows), $streams));
        sort($accounts);

        $differences = [];
        foreach ($accounts as $accountUuid) {
            $aggregate = AssetTransactionAggregate::retrieve($accountUuid);
            $balances = $aggregate->getAllBalances();
            $assets = array_unique(array_merge(array_keys($balances), array_keys($rows[$accountUuid] ?? [])));
            sort($assets);

            foreach ($assets as $assetCode) {
                $stream = $balances[$assetCode] ?? 0;
                $row = $rows[$accountUuid][$assetCode] ?? 0;

                if ($stream !== $row) {
                    $differences[] = [
                        'account_uuid'   => $accountUuid,
                        'asset_code'     => (string) $assetCode,
                        'stream'         => $stream,
                        'row'            => $row,
                        'stream_version' => $aggregate->streamVersion(),
                    ];
                }
            }
        }

        return $differences;
    }

    /**
     * Completed asset transfers and asset transactions stored before the
     * stream was the truth that never moved money: no posting and no claim
     * of the projector that used to apply them.
     *
     * @return list<array{event: string, aggregate_uuid: string, stored_event_id: int}>
     */
    public function unappliedRecords(): array
    {
        $kinds = [
            AssetTransferCompleted::class  => ['asset_transfer_completed', AssetTransferProjector::PROJECTION, 'transfer'],
            AssetTransactionCreated::class => ['asset_transaction_created', AssetTransactionProjector::PROJECTION, 'transaction'],
        ];

        $claims = (new AccountBalance())->getConnection()->table(AppliedStoredEvents::TABLE);

        $unapplied = [];
        foreach ($kinds as $class => [$alias, $projection, $kind]) {
            $stored = EloquentStoredEvent::query()
                ->whereIn('event_class', [$alias, $class])
                ->orderBy('id')
                ->select(['id', 'aggregate_uuid'])
                ->get();

            foreach ($stored as $event) {
                $aggregateUuid = (string) $event->aggregate_uuid;
                $reference = $kind === 'transfer'
                    ? AssetTransferBooking::reference($aggregateUuid)
                    : AssetTransactionBooking::reference($aggregateUuid);

                if (Models\LedgerPosting::query()->where('reference', $reference)->exists()) {
                    continue;
                }

                if ((clone $claims)->where('projection', $projection)->where('stored_event_id', (string) $event->id)->exists()) {
                    continue;
                }

                $unapplied[] = [
                    'event'           => class_basename($class),
                    'aggregate_uuid'  => $aggregateUuid,
                    'stored_event_id' => (int) $event->id,
                ];
            }
        }

        return $unapplied;
    }
}

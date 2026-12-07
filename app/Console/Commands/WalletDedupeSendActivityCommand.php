<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\MobilePayment\Models\ActivityFeedItem;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Domain\Wallet\Services\EvmTransactionProcessor;
use Illuminate\Console\Command;

/**
 * Removes the second activity row that an EVM send got before the fix in
 * WalletSendRecordObserver: the webhook mirrored the transfer before the send
 * had its tx hash. The send's own row stays, and so does the recipient's row.
 * Dry run unless --apply is given.
 */
class WalletDedupeSendActivityCommand extends Command
{
    protected $signature = 'wallet:dedupe-send-activity
        {--apply : Delete the duplicate rows (without it, only counts are printed)}';

    protected $description = 'Remove the duplicate activity row of EVM sends that the webhook mirrored before the send had its tx hash';

    public function handle(): int
    {
        $ids = [];
        WalletSendRecord::query()
            ->whereNotNull('tx_hash')
            ->where('tx_hash', 'like', '0x%')
            ->select(['id', 'user_id', 'network', 'tx_hash'])
            ->chunkById(500, function ($records) use (&$ids): void {
                foreach ($records as $record) {
                    $found = ActivityFeedItem::query()
                        ->where('user_id', $record->user_id)
                        ->where('reference_type', 'evm_tx')
                        ->where('reference_id', EvmTransactionProcessor::txHashToReferenceId((string) $record->network, (string) $record->tx_hash))
                        ->pluck('id')
                        ->all();
                    array_push($ids, ...$found);
                }
            });

        $this->info(count($ids) . ' duplicate row(s) found.');

        if (! $this->option('apply')) {
            $this->line('Dry run. Nothing was changed. Run again with --apply to delete them.');

            return self::SUCCESS;
        }

        $deleted = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $deleted += ActivityFeedItem::query()->whereIn('id', $chunk)->delete();
        }
        $this->info("{$deleted} row(s) deleted.");

        return self::SUCCESS;
    }
}

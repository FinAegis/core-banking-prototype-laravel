<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Wallet\Models\WalletSendRecord;
use App\Domain\Wallet\Services\Conversion\ConversionActivity;
use Illuminate\Console\Command;
use Throwable;

/**
 * Writes the activity row of confirmed conversions that have none, for
 * conversions confirmed before rows were written. Safe to run again.
 */
class WalletBackfillConversionActivityCommand extends Command
{
    protected $signature = 'wallet:backfill-conversion-activity';

    protected $description = 'Write the activity row of confirmed token conversions that have none';

    public function handle(ConversionActivity $activity): int
    {
        $written = 0;
        WalletSendRecord::query()
            ->where('status', WalletSendRecord::STATUS_CONFIRMED)
            ->whereNotNull('tx_hash')
            ->orderBy('confirmed_at')
            ->get()
            ->filter(fn (WalletSendRecord $record): bool => ConversionActivity::isConversion($record))
            ->each(function (WalletSendRecord $record) use ($activity, &$written): void {
                try {
                    if ($activity->record($record) !== null) {
                        $written++;
                    }
                } catch (Throwable $e) {
                    $this->error("{$record->public_id}: not written ({$e->getMessage()}).");
                }
            });

        $this->info("Wrote or updated {$written} conversion row(s).");

        return self::SUCCESS;
    }
}

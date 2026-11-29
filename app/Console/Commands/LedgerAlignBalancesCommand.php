<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Account\Ledger\BalanceComparison;
use App\Domain\Account\Ledger\Exceptions\PostingRefused;
use App\Domain\Account\Ledger\LedgerPostingService;
use Illuminate\Console\Command;

/**
 * Brings each account's stream in line with the balances that were written
 * before the stream was the truth. Each difference gets one align posting: an
 * AssetBalanceAligned event the stream counts and the projector ignores, so
 * no balance row moves and no history row is written.
 *
 * A dry run unless --apply. Each delta is recomputed inside its own posting
 * transaction with the balance row locked, so live traffic cannot make it
 * stale. Run it once at deploy, in maintenance mode with the queue workers
 * stopped (docs/operations/ledger-balances.md); show the dry run to the
 * owner first, then run ledger:verify-balances.
 */
final class LedgerAlignBalancesCommand extends Command
{
    protected $signature = 'ledger:align-balances
                            {--apply : Record the align postings (without it, only list them)}';

    protected $description = 'Align each account event stream to its recorded account balances (dry run unless --apply)';

    public function handle(BalanceComparison $comparison, LedgerPostingService $ledger): int
    {
        $differences = $comparison->differences();

        if ($differences === []) {
            $this->info('Nothing to align.');

            return self::SUCCESS;
        }

        $apply = (bool) $this->option('apply');
        $this->line($apply ? 'Aligning ' . count($differences) . ' balance(s):' : 'Dry run: ' . count($differences) . ' balance(s) would be aligned:');
        $this->table(
            ['Account', 'Asset', 'Stream', 'Row', 'Delta'],
            array_map(fn (array $d): array => [$d['account_uuid'], $d['asset_code'], $d['stream'], $d['row'], $d['row'] - $d['stream']], $differences)
        );

        if (! $apply) {
            return self::SUCCESS;
        }

        $aligned = 0;
        $failed = 0;
        foreach ($differences as $difference) {
            try {
                // Recomputed inside the posting transaction, with the row locked.
                if ($ledger->alignToRecordedBalance($difference['account_uuid'], $difference['asset_code']) !== null) {
                    $aligned++;
                }
            } catch (PostingRefused $refused) {
                $failed++;
                $this->error("{$difference['account_uuid']} {$difference['asset_code']}: {$refused->getMessage()}");
            }
        }

        $this->info("Aligned {$aligned} balance(s).");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}

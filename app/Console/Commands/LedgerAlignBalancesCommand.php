<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Account\Ledger\BalanceComparison;
use App\Domain\Account\Ledger\Exceptions\PostingRefused;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use Illuminate\Console\Command;

/**
 * Brings each account's stream in line with the balances that were written
 * before the stream was the truth. Each difference gets one align posting: an
 * AssetBalanceAligned event the stream counts and the projector ignores, so
 * no balance row moves and no history row is written.
 *
 * A dry run unless --apply. Run it once at deploy, show the dry run to the
 * owner first, then ledger:verify-balances.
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

        $failed = 0;
        foreach ($differences as $difference) {
            try {
                $ledger->post(new PostingRequest(
                    reference: "align:{$difference['account_uuid']}:{$difference['asset_code']}:{$difference['stream_version']}",
                    kind: 'align',
                    legs: [new PostingLeg(
                        $difference['account_uuid'],
                        $difference['asset_code'],
                        $difference['row'] - $difference['stream'],
                        'align',
                        'Aligned to the recorded balance'
                    )],
                    metadata: ['stream_before' => $difference['stream'], 'row' => $difference['row']],
                ));
            } catch (PostingRefused $refused) {
                $failed++;
                $this->error("{$difference['account_uuid']} {$difference['asset_code']}: {$refused->getMessage()}");
            }
        }

        $this->info('Aligned ' . (count($differences) - $failed) . ' balance(s).');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}

<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Account\Ledger\BalanceComparison;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Checks that every account_balances row equals its account stream, the truth
 * for a balance. A row changed outside LedgerPostingService shows up here.
 * Old completed asset records that never moved money are listed as warnings.
 * Writes nothing; exits 1 when a balance differs.
 */
final class LedgerVerifyBalancesCommand extends Command
{
    protected $signature = 'ledger:verify-balances
                            {--json : Print the findings as JSON}';

    protected $description = 'Check that every account balance equals its account event stream';

    public function handle(BalanceComparison $comparison): int
    {
        // A posting that commits between reading a row and its stream looks
        // like a mismatch for a moment, so only a difference that is still
        // there on a second look is reported.
        $first = $comparison->differences();
        $mismatches = [];
        if ($first !== []) {
            $again = [];
            foreach ($comparison->differences() as $difference) {
                $again["{$difference['account_uuid']}|{$difference['asset_code']}"] = $difference;
            }
            foreach ($first as $difference) {
                $key = "{$difference['account_uuid']}|{$difference['asset_code']}";
                if (isset($again[$key])) {
                    $mismatches[] = $again[$key];
                }
            }
        }
        $unapplied = $comparison->unappliedRecords();

        if ($mismatches !== []) {
            Log::critical('Account balances differ from their streams', [
                'count'      => count($mismatches),
                'mismatches' => array_slice($mismatches, 0, 50),
            ]);
        }

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'mismatches'        => $mismatches,
                'unapplied_records' => $unapplied,
            ], JSON_PRETTY_PRINT));

            return $mismatches === [] ? self::SUCCESS : self::FAILURE;
        }

        if ($mismatches === []) {
            $this->info('All account balances match their streams.');
        } else {
            $this->error(count($mismatches) . ' balance(s) differ from their account stream:');
            $this->table(
                ['Account', 'Asset', 'Stream', 'Row'],
                array_map(fn (array $m): array => [$m['account_uuid'], $m['asset_code'], $m['stream'], $m['row']], $mismatches)
            );
        }

        if ($unapplied !== []) {
            $this->warn(count($unapplied) . ' old record(s) never moved money (no posting, never applied):');
            $this->table(
                ['Event', 'Aggregate', 'Stored event'],
                array_map(fn (array $u): array => [$u['event'], $u['aggregate_uuid'], $u['stored_event_id']], $unapplied)
            );
        }

        return $mismatches === [] ? self::SUCCESS : self::FAILURE;
    }
}

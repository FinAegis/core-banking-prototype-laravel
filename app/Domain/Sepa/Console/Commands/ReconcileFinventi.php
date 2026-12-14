<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Domain\Sepa\Finventi\FinventiReconciliation;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Compares one day of SEPA payments with Finventi's own list of payments
 * and opens an operator case for every difference (see
 * FinventiReconciliation). It runs each night for the day before; an
 * operator can run it again for any past day with --date. Running it twice
 * opens no case twice.
 *
 * Returns at once unless SEPA runs on the Finventi transport.
 */
final class ReconcileFinventi extends Command
{
    protected $signature = 'sepa:finventi-reconcile {--date= : The day to check (YYYY-MM-DD, UTC); yesterday when left out}';

    protected $description = 'Compare one day of SEPA payments with the payment list at Finventi';

    public function handle(FinventiReconciliation $reconciliation): int
    {
        if (! (bool) config('sepa.enabled', false) || config('sepa.transport') !== 'finventi') {
            $this->line('SEPA does not run on Finventi, so there is nothing to reconcile.');

            return self::SUCCESS;
        }

        $option = $this->option('date');
        $day = now()->utc()->subDay()->startOfDay();
        if (is_string($option) && $option !== '') {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $option) !== 1) {
                $this->error('The date must be written as YYYY-MM-DD.');

                return self::FAILURE;
            }
            $day = Carbon::createFromFormat('Y-m-d', $option, 'UTC');
            if (! $day instanceof Carbon) {
                $this->error('The date must be written as YYYY-MM-DD.');

                return self::FAILURE;
            }
            $day = $day->startOfDay();
        }

        if (! $day->lessThan(now()->utc()->startOfDay())) {
            $this->error('Only a day that has ended can be reconciled.');

            return self::FAILURE;
        }

        try {
            $result = $reconciliation->run($day);
        } catch (Throwable $e) {
            Log::error('SEPA: the Finventi reconciliation could not run.', ['day' => $day->toDateString(), 'error' => mb_substr($e->getMessage(), 0, 300)]);
            $this->error('The reconciliation could not run: ' . mb_substr($e->getMessage(), 0, 300));

            return self::FAILURE;
        }

        $this->line("Checked {$result['checked']} of {$result['listed']} Finventi payments for {$day->toDateString()}; {$result['cases']} new cases opened.");

        return self::SUCCESS;
    }
}

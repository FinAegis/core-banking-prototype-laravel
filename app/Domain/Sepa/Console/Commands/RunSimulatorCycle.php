<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Domain\Sepa\Transport\SimulatorTransport;
use Illuminate\Console\Command;

/**
 * One settlement cycle of the CENTROlink simulator. Scheduled every minute;
 * it does nothing unless SEPA is on with the simulator transport.
 */
final class RunSimulatorCycle extends Command
{
    protected $signature = 'sepa:simulator-cycle';

    protected $description = 'Run one settlement cycle of the CENTROlink simulator (demo only)';

    public function handle(): int
    {
        if (! (bool) config('sepa.enabled', false) || config('sepa.transport') !== 'simulator' || app()->environment('production')) {
            return self::SUCCESS;
        }

        $processed = app(SimulatorTransport::class)->runCycle();
        $this->line("Processed {$processed} simulator messages.");

        return self::SUCCESS;
    }
}

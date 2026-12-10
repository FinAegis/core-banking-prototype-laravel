<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Domain\Sepa\Transport\SimulatorTransport;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;

/**
 * The CENTROlink simulator sends its statement (camt.053) for one day, and
 * reconciliation checks it. Scheduled at 00:15 UTC for the day before; it
 * does nothing unless SEPA is on with the simulator transport.
 */
final class SimulatorStatement extends Command
{
    protected $signature = 'sepa:simulator-statement {--date= : The business day, YYYY-MM-DD (default: yesterday, UTC)}';

    protected $description = 'Send the CENTROlink simulator statement for one day and reconcile it (demo only)';

    public function handle(): int
    {
        if (! (bool) config('sepa.enabled', false) || config('sepa.transport') !== 'simulator' || app()->environment('production')) {
            $this->line('SEPA is off or does not use the simulator, so there is no statement to send.');

            return self::SUCCESS;
        }

        $date = $this->option('date');
        $utc = new DateTimeZone('UTC');

        if (is_string($date) && $date !== '') {
            $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $utc);
            if ($day === false || $day->format('Y-m-d') !== $date) {
                $this->error('The date must be a day in the form YYYY-MM-DD.');

                return self::FAILURE;
            }
        } else {
            $day = (new DateTimeImmutable('yesterday', $utc));
        }

        $statement = app(SimulatorTransport::class)->produceStatement($day);
        $this->line(sprintf('Sent the statement for %s with %d entries.', $day->format('Y-m-d'), count($statement->entries)));

        return self::SUCCESS;
    }
}

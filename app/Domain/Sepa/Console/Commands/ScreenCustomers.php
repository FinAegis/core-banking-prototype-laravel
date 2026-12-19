<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Domain\Sepa\Screening\ManualDesignations;
use App\Domain\Sepa\Services\CustomerScreening;
use Illuminate\Console\Command;

/**
 * Checks every SEPA customer against the sanctions list. It runs daily and
 * right after every changed EU list (Regulation (EU) No 260/2012, Article
 * 5d(1)). With --new-designations it runs every minute and checks the
 * customers only when a designation entered by hand was not checked yet.
 * Returns at once while SEPA is off.
 */
final class ScreenCustomers extends Command
{
    protected $signature = 'sepa:screen-customers
                            {--new-designations : Check the customers only when a designation entered by hand was not checked yet}';

    protected $description = 'Check every SEPA customer against the sanctions list';

    public function handle(CustomerScreening $screening, ManualDesignations $designations): int
    {
        if (! (bool) config('sepa.enabled', false)) {
            return self::SUCCESS;
        }

        if ((bool) $this->option('new-designations')) {
            $counts = $designations->checkCustomers($screening);
            if ($counts !== null) {
                $this->info(sprintf('Customers checked against the new entries: %d clear, %d on a list, %d not checked.', $counts['clear'], $counts['hit'], $counts['unavailable']));
            }

            return self::SUCCESS;
        }

        $counts = $screening->screenAll();
        $this->info(sprintf('Customers checked: %d clear, %d on the list, %d not checked.', $counts['clear'], $counts['hit'], $counts['unavailable']));

        // Customers who could not be checked cannot pay; the screening
        // already told the operator why.
        return $counts['unavailable'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}

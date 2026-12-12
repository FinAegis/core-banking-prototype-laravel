<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Domain\Sepa\Services\CustomerScreening;
use Illuminate\Console\Command;

/**
 * Checks every SEPA customer against the sanctions list. It runs daily and
 * right after every changed EU list (Regulation (EU) No 260/2012, Article
 * 5d(1)). Returns at once while SEPA is off.
 */
final class ScreenCustomers extends Command
{
    protected $signature = 'sepa:screen-customers';

    protected $description = 'Check every SEPA customer against the sanctions list';

    public function handle(CustomerScreening $screening): int
    {
        if (! (bool) config('sepa.enabled', false)) {
            return self::SUCCESS;
        }

        $counts = $screening->screenAll();
        $this->info(sprintf('Customers checked: %d clear, %d on the list, %d not checked.', $counts['clear'], $counts['hit'], $counts['unavailable']));

        // Customers who could not be checked cannot pay; the screening
        // already told the operator why.
        return $counts['unavailable'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}

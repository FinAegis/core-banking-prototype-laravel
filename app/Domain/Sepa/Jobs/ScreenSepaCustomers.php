<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Jobs;

use App\Domain\Sepa\Services\CustomerScreening;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Checks every SEPA customer against the lists at once, for example right
 * after an operator entered a designation by hand (legal review point M6).
 */
final class ScreenSepaCustomers implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 1800;

    public function __construct(public readonly string $trigger)
    {
    }

    public function handle(CustomerScreening $screening): void
    {
        if (! (bool) config('sepa.enabled', false)) {
            return;
        }

        $screening->screenAll($this->trigger);
    }
}

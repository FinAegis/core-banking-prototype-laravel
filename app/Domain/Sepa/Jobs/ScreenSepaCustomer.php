<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Jobs;

use App\Domain\Sepa\Services\CustomerScreening;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Screens one SEPA customer again after their display name changed or an
 * identity check was completed. The guidelines on restrictive measures ask
 * for a new check whenever the customer's details change.
 */
final class ScreenSepaCustomer implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly int $userId)
    {
    }

    public function handle(CustomerScreening $screening): void
    {
        if (! (bool) config('sepa.enabled', false)) {
            return;
        }

        $user = User::query()->find($this->userId);
        if ($user instanceof User) {
            $screening->screen($user);
        }
    }
}

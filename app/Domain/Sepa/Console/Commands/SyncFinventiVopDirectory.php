<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Domain\Sepa\Finventi\FinventiVopDirectory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps Finventi's payee check list of our customers up to date (see
 * FinventiVopDirectory). Runs every fifteen minutes and returns at once
 * while the list is off.
 */
final class SyncFinventiVopDirectory extends Command
{
    protected $signature = 'sepa:finventi-vop-directory
                            {--dry-run : Only count what would be sent}
                            {--retry-failed : Try the IBANs Finventi refused again}';

    protected $description = 'Send our SEPA IBANs and holder names to the Finventi payee check list';

    public function handle(FinventiVopDirectory $directory): int
    {
        if (! FinventiVopDirectory::isEnabled()) {
            $this->line('The Finventi payee check list is off. It needs SEPA_ENABLED=true and SEPA_FINVENTI_VOP_DIRECTORY=true.');

            return self::SUCCESS;
        }

        if ((bool) $this->option('dry-run')) {
            $pending = $directory->pending();
            $this->line("A dry run: {$pending['add']} to add, {$pending['update']} to update, {$pending['remove']} to take off.");

            return self::SUCCESS;
        }

        $lock = Cache::lock('sepa:finventi:vop-directory', 900);
        if (! $lock->get()) {
            $this->line('Another run is still working on the list.');

            return self::SUCCESS;
        }

        try {
            if ((bool) $this->option('retry-failed')) {
                $this->line($directory->retryFailed() . ' refused IBANs will be tried again.');
            }

            $result = $directory->sync();
        } finally {
            $lock->release();
        }

        $this->line("Listed {$result['listed']}, taken off {$result['removed']}, refused {$result['failed']}.");
        if ($result['stopped'] !== null) {
            $this->line('The run stopped early: ' . $result['stopped']);
        }

        return $result['refused'] ? self::FAILURE : self::SUCCESS;
    }
}

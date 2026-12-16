<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Domain\Sepa\Finventi\FinventiVopDirectory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Keeps Finventi's payee check list of our customers up to date (see
 * FinventiVopDirectory). Runs every fifteen minutes and returns at once
 * while the list is off.
 *
 * With --remove-all it takes every IBAN we listed off the list of the
 * configured tenant instead, for example before leaving that tenant. That
 * needs the list switched off, or the next run would add them all again.
 */
final class SyncFinventiVopDirectory extends Command
{
    protected $signature = 'sepa:finventi-vop-directory
                            {--dry-run : Only count what would be sent, or with --remove-all what would be taken off}
                            {--retry-failed : Try the IBANs Finventi refused again}
                            {--remove-all : Take every IBAN we listed off the list of the configured tenant}';

    protected $description = 'Send our SEPA IBANs and holder names to the Finventi payee check list';

    public function handle(FinventiVopDirectory $directory): int
    {
        if ((bool) $this->option('remove-all')) {
            return $this->removeAll($directory);
        }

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

        $this->warnAboutOtherTenants($directory);

        return $result['refused'] ? self::FAILURE : self::SUCCESS;
    }

    private function removeAll(FinventiVopDirectory $directory): int
    {
        if ((bool) $this->option('dry-run')) {
            $this->line('A dry run: ' . $directory->removeAllCount() . ' to take off.');

            return self::SUCCESS;
        }

        if (! (bool) config('sepa.enabled', false)) {
            $this->error('SEPA is off, so the Finventi payee check list cannot be reached.');

            return self::FAILURE;
        }

        if (FinventiVopDirectory::isEnabled()) {
            $this->error('Switch the list off first (SEPA_FINVENTI_VOP_DIRECTORY=false). Otherwise the next run adds every IBAN again.');

            return self::FAILURE;
        }

        $lock = Cache::lock('sepa:finventi:vop-directory', 900);
        if (! $lock->get()) {
            $this->line('Another run is still working on the list.');

            return self::FAILURE;
        }

        try {
            $result = $directory->removeAll();
        } finally {
            $lock->release();
        }

        $this->line("Taken off {$result['removed']}, refused {$result['failed']}.");
        if ($result['stopped'] !== null) {
            $this->line('The run stopped early: ' . $result['stopped'] . ' Run the same command again to go on.');
        }

        return $result['refused'] || $result['stopped'] !== null || $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * IBANs listed under a tenant that is no longer configured stay on that
     * tenant's list, with their holders' names, until they are taken off
     * with that tenant's settings.
     */
    private function warnAboutOtherTenants(FinventiVopDirectory $directory): void
    {
        foreach ($directory->otherTenants() as $tenant => $count) {
            $message = ($count === 1 ? '1 IBAN is' : "{$count} IBANs are")
                . " still on the payee check list of the Finventi tenant {$tenant}, which is no longer configured here."
                . ' Configure that tenant again, switch the list off and run sepa:finventi-vop-directory --remove-all, or ask Finventi to delete them.';
            $this->warn($message);
            Log::warning('SEPA: IBANs are still on the payee check list of a Finventi tenant that is no longer configured.', ['tenant_key' => $tenant, 'ibans' => $count]);
        }
    }
}

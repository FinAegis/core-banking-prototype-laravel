<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Domain\Sepa\Finventi\FinventiAccountRegistry;
use App\Domain\Sepa\Models\SepaAccountIban;
use App\Domain\Sepa\Models\SepaFinventiAccount;
use Illuminate\Console\Command;

/**
 * Registers existing SEPA IBANs with Finventi's Accounts API (see
 * FinventiAccountRegistry). Without --apply it only lists the IBANs it would
 * register, because each registration may cost money once Finventi's free
 * accounts are used up.
 */
final class RegisterFinventiAccounts extends Command
{
    protected $signature = 'sepa:finventi-register-accounts
                            {--apply : Register them; without it the IBANs are only listed}
                            {--retry-failed : Mark refused registrations to be tried again (with --apply)}
                            {--limit=100 : The most IBANs to handle in one run}';

    protected $description = 'Register existing SEPA IBANs with Finventi (a dry run unless --apply)';

    public function handle(FinventiAccountRegistry $registry): int
    {
        if (! FinventiAccountRegistry::isEnabled()) {
            $this->error('Account registration is off. It needs SEPA on Finventi and SEPA_FINVENTI_REGISTER_ACCOUNTS=true.');

            return self::FAILURE;
        }

        if ((bool) $this->option('retry-failed')) {
            $failed = SepaFinventiAccount::query()->where('status', SepaFinventiAccount::FAILED);
            if (! (bool) $this->option('apply')) {
                $this->line("A dry run: {$failed->count()} refused registrations would be tried again. Run again with --apply.");

                return self::SUCCESS;
            }
            $count = $failed->update(['status' => SepaFinventiAccount::PENDING]);
            $this->line("{$count} refused registrations will be tried again by the next sepa:finventi-sync run.");

            return self::SUCCESS;
        }

        $limit = max(1, min(1000, (int) $this->option('limit')));
        $rows = $registry->unregistered(null, $limit);
        if ($rows->isEmpty()) {
            $this->line('Every SEPA IBAN is registered with Finventi or was refused.');

            return self::SUCCESS;
        }

        if (! (bool) $this->option('apply')) {
            $this->table(['IBAN', 'Account', 'Allocated'], $rows->map(fn (SepaAccountIban $row): array => [
                (string) $row->iban,
                $row->account_uuid,
                $row->created_at?->toDateTimeString() ?? '',
            ])->all());
            $this->line("A dry run: {$rows->count()} IBANs would be registered. Run again with --apply to register them.");

            return self::SUCCESS;
        }

        if ($registry->limitReached()) {
            $this->error('Finventi\'s account limit was reached. Resolve the finventi_account_limit case once the paid Accounts API is agreed, then run this again.');

            return self::FAILURE;
        }

        $counts = $registry->registerEach($rows);
        $this->line("Registered {$counts['registered']}, to try again {$counts['pending']}, refused {$counts['failed']}.");

        return self::SUCCESS;
    }
}

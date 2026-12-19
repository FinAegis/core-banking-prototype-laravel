<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Console\Commands\UserBlockCommand;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\SanctionsFreeze;
use App\Domain\Sepa\Services\SepaApprovals;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Decide a customer the sanctions check found on the list. "cleared" means
 * another person: an allow-list entry is stored for the customer's current
 * name and birth date. "confirmed" freezes the whole customer
 * (SanctionsFreeze): their accounts are frozen and their access is blocked.
 * The case says what to freeze with partners and to report. A later
 * "cleared" leaves the freeze and the block for an operator to lift.
 */
final class DecideCustomerHit extends Command
{
    protected $signature = 'sepa:customer-hit
                            {user : The customer\'s user uuid}
                            {decision : cleared (another person) or confirmed (the listed person)}
                            {--note= : What was checked, and why}
                            {--operator-email= : The admin who decides}';

    protected $description = 'Decide a SEPA customer that the sanctions check found on the list';

    public function handle(CustomerScreening $screening, SepaApprovals $approvals): int
    {
        $operator = UserBlockCommand::operator((string) $this->option('operator-email'));
        if ($operator === null) {
            $this->error('--operator-email must name an admin.');

            return self::FAILURE;
        }

        $customer = User::query()->where('uuid', (string) $this->argument('user'))->first();
        if (! $customer instanceof User) {
            $this->error('No user has this id.');

            return self::FAILURE;
        }

        // Clearing a hit is only requested here: a second administrator
        // approves it in the admin panel.
        if ($this->argument('decision') === 'cleared' && SepaApprovals::required()) {
            try {
                $approval = $approvals->request(SepaApprovals::CLEAR_CUSTOMER_HIT, $customer, (string) $this->option('note'), $operator, SepaApprovals::VIA_CONSOLE);
            } catch (SepaOperatorRefused $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
            $this->info("The decision waits for a second approval (request {$approval->uuid}). " . SepaApprovals::CONSOLE_TEXT);

            return self::SUCCESS;
        }

        try {
            $status = $screening->decide($customer, (string) $this->argument('decision'), $operator, (string) $this->option('note'));
        } catch (SepaOperatorRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($this->argument('decision') === 'confirmed') {
            $this->info('The customer is frozen. Their accounts are frozen and their access is blocked. The open customer_frozen case says what to freeze with the partners and what to report.');

            return self::SUCCESS;
        }

        $this->info(match ($status) {
            CustomerScreening::CLEAR   => 'The customer can use SEPA again.',
            CustomerScreening::BLOCKED => 'The customer stays blocked.',
            default                    => 'The customer could not be checked again; SEPA stays stopped for them until the list is available.',
        });
        if ($customer->refresh()->isBlocked() && str_starts_with((string) $customer->blocked_reason, SanctionsFreeze::REASON_PREFIX)) {
            $this->warn('The accounts stay frozen and the access stays blocked from the earlier confirmation. To lift them, unfreeze the accounts in the admin panel and run php artisan user:unblock.');
        }

        return self::SUCCESS;
    }
}

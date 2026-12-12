<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Console\Commands\UserBlockCommand;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Decide a customer the sanctions check found on the list. "cleared" means
 * another person: an allow-list entry is stored for the customer's current
 * name and birth date. "confirmed" keeps the customer blocked; report them
 * to the authority.
 */
final class DecideCustomerHit extends Command
{
    protected $signature = 'sepa:customer-hit
                            {user : The customer\'s user uuid}
                            {decision : cleared (another person) or confirmed (the listed person)}
                            {--note= : What was checked, and why}
                            {--operator-email= : The admin who decides}';

    protected $description = 'Decide a SEPA customer that the sanctions check found on the list';

    public function handle(CustomerScreening $screening): int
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

        try {
            $status = $screening->decide($customer, (string) $this->argument('decision'), $operator, (string) $this->option('note'));
        } catch (SepaOperatorRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(match ($status) {
            CustomerScreening::CLEAR   => 'The customer can use SEPA again.',
            CustomerScreening::BLOCKED => 'The customer stays blocked.',
            default                    => 'The customer could not be checked again; SEPA stays stopped for them until the list is available.',
        });

        return self::SUCCESS;
    }
}

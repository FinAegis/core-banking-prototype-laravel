<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Console\Commands\UserBlockCommand;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\SepaApprovals;
use App\Domain\Sepa\Services\SepaOperatorActions;
use Illuminate\Console\Command;

/**
 * Decide a payment that is stuck or unknown, after checking it with the
 * payment system. A sent payment becomes settled or rejected (the money
 * comes back); a received one becomes credited or rejected. A payment held
 * after a sanctions hit is sent (the match was false; the payee is cleared)
 * or rejected (the money comes back).
 */
final class DecidePayment extends Command
{
    protected $signature = 'sepa:decide
                            {payment : The payment uuid}
                            {outcome : settled or rejected for a sent payment; credited or rejected for a received one; frozen for a received sanctions hit; credited releases a frozen one; sent or rejected for a held one}
                            {--note= : What was checked with the payment system}
                            {--authorisation= : The number of the authorisation from the authority, needed to release money whose freeze was confirmed}
                            {--operator-email= : The admin who decides}';

    protected $description = 'Decide a stuck or unknown SEPA payment';

    public function handle(SepaOperatorActions $actions, SepaApprovals $approvals): int
    {
        $operator = UserBlockCommand::operator((string) $this->option('operator-email'));
        if ($operator === null) {
            $this->error('--operator-email must name an admin.');

            return self::FAILURE;
        }

        $note = trim((string) $this->option('note'));
        if ($note === '') {
            $this->error('--note must say what was checked with the payment system.');

            return self::FAILURE;
        }

        $payment = SepaPayment::query()->where('uuid', (string) $this->argument('payment'))->first();
        if (! $payment instanceof SepaPayment) {
            $this->error('No payment has this id.');

            return self::FAILURE;
        }

        // Releasing frozen money and sending a held payment are only requested
        // here: a second administrator approves them in the admin panel.
        $outcome = (string) $this->argument('outcome');
        $authorisation = $this->option('authorisation') !== null ? (string) $this->option('authorisation') : null;
        $needs = SepaApprovals::forDecision($payment, $outcome);
        if ($needs !== null && SepaApprovals::required()) {
            try {
                $approval = $approvals->request($needs, $payment, $note, $operator, SepaApprovals::VIA_CONSOLE, $authorisation);
            } catch (SepaOperatorRefused $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
            $this->info("The decision waits for a second approval (request {$approval->uuid}). " . SepaApprovals::CONSOLE_TEXT);

            return self::SUCCESS;
        }

        try {
            $decided = $actions->decide($payment, $outcome, $operator, $note, null, $authorisation);
        } catch (SepaOperatorRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (! $decided) {
            $this->warn('The payment changed while it was being decided. Look at it again.');

            return self::FAILURE;
        }

        $this->info("The payment is now {$payment->refresh()->status->value}.");

        return self::SUCCESS;
    }
}

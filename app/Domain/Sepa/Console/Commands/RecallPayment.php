<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Console\Commands\UserBlockCommand;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\SepaRecallService;
use Illuminate\Console\Command;

/**
 * Ask the receiving bank to send back a settled payment we sent (camt.056).
 */
final class RecallPayment extends Command
{
    protected $signature = 'sepa:recall
                            {payment : The payment id (uuid)}
                            {--reason= : DUPL, TECH, FRAD, AC03, AM09 or CUST}
                            {--operator-email= : The admin who decided the recall}';

    protected $description = 'Recall a settled SEPA payment we sent';

    public function handle(SepaRecallService $recalls): int
    {
        $operator = UserBlockCommand::operator((string) $this->option('operator-email'));
        if ($operator === null) {
            $this->error('--operator-email must name an admin.');

            return self::FAILURE;
        }

        $payment = SepaPayment::query()->where('uuid', (string) $this->argument('payment'))->first();
        if (! $payment instanceof SepaPayment) {
            $this->error('No SEPA payment has this id.');

            return self::FAILURE;
        }

        try {
            $recalls->recallOutgoing($payment, strtoupper((string) $this->option('reason')), $operator);
        } catch (SepaOperatorRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('The recall was sent. The answer arrives as a return or a refusal.');

        return self::SUCCESS;
    }
}

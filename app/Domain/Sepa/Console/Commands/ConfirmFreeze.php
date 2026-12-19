<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Console\Commands\UserBlockCommand;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\SepaFreezeDecisions;
use Illuminate\Console\Command;

/**
 * Confirm that frozen incoming money stays frozen, after the match was found
 * true, and choose what the customer is told (legal review of 2026-12-18,
 * point S1). Running it again changes the message.
 */
final class ConfirmFreeze extends Command
{
    protected $signature = 'sepa:confirm-freeze
                            {payment : The id of the frozen payment}
                            {--notice= : sanctions (frozen under EU sanctions law, with how to ask for an authorisation) or legal_reasons (held for legal reasons, nothing more). Required}
                            {--note= : Why the match is true}
                            {--operator-email= : The admin who decided it}';

    protected $description = 'Confirm that frozen SEPA money stays frozen and choose the customer message';

    public function handle(SepaFreezeDecisions $decisions): int
    {
        $operator = UserBlockCommand::operator((string) $this->option('operator-email'));
        if ($operator === null) {
            $this->error('--operator-email must name an admin.');

            return self::FAILURE;
        }

        $notice = (string) $this->option('notice');
        if (! array_key_exists($notice, SepaFreezeDecisions::NOTICES)) {
            $this->error('Choose what the customer is told with --notice=sanctions or --notice=legal_reasons.');

            return self::FAILURE;
        }

        $payment = SepaPayment::query()->where('uuid', (string) $this->argument('payment'))->first();
        if (! $payment instanceof SepaPayment) {
            $this->error('No SEPA payment has this id.');

            return self::FAILURE;
        }

        try {
            $decisions->confirm($payment, $operator, (string) $this->option('note'), $notice);
        } catch (SepaOperatorRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('The freeze is confirmed. The case is closed, and the customer sees the message you chose.');

        return self::SUCCESS;
    }
}

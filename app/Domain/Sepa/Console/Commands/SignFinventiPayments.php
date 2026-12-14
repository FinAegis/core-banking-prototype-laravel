<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Console\Commands\UserBlockCommand;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Finventi\FinventiSigning;
use App\Domain\Sepa\Models\SepaPayment;
use Illuminate\Console\Command;

/**
 * Lists the SEPA payments Finventi holds for a second signature, or signs
 * one on an admin's approval with the separate signing client (see
 * FinventiSigning). Each payment is signed on its own, after a person has
 * checked it. With --cancel the payment is cancelled at Finventi instead and
 * the customer is refunded, which is the only way out while no signing
 * client is configured.
 */
final class SignFinventiPayments extends Command
{
    protected $signature = 'sepa:finventi-sign
                            {--payment= : The payment id (uuid) to sign; without it the waiting payments are listed}
                            {--operator-email= : The admin who checked and approves the payment}
                            {--cancel : Cancel the payment at Finventi and refund the customer instead of signing it}';

    protected $description = 'List, sign or cancel the SEPA payments that Finventi holds for a second signature';

    public function handle(FinventiSigning $signing): int
    {
        $uuid = (string) $this->option('payment');
        if ($uuid === '') {
            $rows = $signing->waiting()->map(fn (SepaPayment $p): array => [
                $p->uuid,
                bcdiv((string) $p->amount_cents, '100', 2) . ' ' . $p->currency,
                $p->creditor_name,
                $p->creditor_iban,
                $p->created_at->toDateTimeString(),
            ])->all();
            if ($rows === []) {
                $this->line('No payment waits for a signature.');

                return self::SUCCESS;
            }
            $this->table(['Payment', 'Amount', 'To', 'IBAN', 'Created'], $rows);

            return self::SUCCESS;
        }

        $operator = UserBlockCommand::operator((string) $this->option('operator-email'));
        if ($operator === null) {
            $this->error('--operator-email must name an admin.');

            return self::FAILURE;
        }

        $payment = SepaPayment::query()->where('uuid', $uuid)->first();
        if (! $payment instanceof SepaPayment) {
            $this->error('No SEPA payment has this id.');

            return self::FAILURE;
        }

        $cancel = (bool) $this->option('cancel');

        try {
            $cancel ? $signing->cancel($payment, $operator) : $signing->sign($payment, $operator);
        } catch (SepaOperatorRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info($cancel ? 'The payment was cancelled at Finventi and the customer was refunded.' : 'The payment was signed. Finventi sends it now.');

        return self::SUCCESS;
    }
}

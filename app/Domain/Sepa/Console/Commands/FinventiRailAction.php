<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Console\Commands\UserBlockCommand;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Finventi\Rails\FinventiDirectDebitCollections;
use App\Domain\Sepa\Finventi\Rails\FinventiDirectDebitDebits;
use App\Domain\Sepa\Finventi\Rails\FinventiReceivedCredits;
use App\Domain\Sepa\Finventi\Rails\FinventiSwiftPayments;
use App\Domain\Sepa\Models\SepaPayment;
use Illuminate\Console\Command;

/**
 * Operator decisions on direct debits, SWIFT and T2 payments through
 * Finventi. The ordinary SEPA decisions (sepa:decide) do not apply to them,
 * because they book in other currencies and under other references.
 *
 * - reverse:      reverse a settled collection we made (AM05, MS02 or MS03);
 * - refund:       ask back a collection taken from our customer (MD06, MD01);
 * - decide-held:  send (sent) or refuse (rejected) a held SWIFT transfer;
 * - return:       send back a credited SWIFT or T2 payment we received;
 * - release:      credit a frozen SWIFT or T2 payment after compliance cleared it.
 */
final class FinventiRailAction extends Command
{
    private const array ACTIONS = ['reverse', 'refund', 'decide-held', 'return', 'release'];

    protected $signature = 'sepa:finventi-rail-action
                            {action : reverse, refund, decide-held, return or release}
                            {payment : The payment id (uuid)}
                            {--reason= : The reason code for reverse, refund and return}
                            {--outcome= : sent or rejected, for decide-held}
                            {--note= : What was checked; required for decide-held and release}
                            {--operator-email= : The admin who decided}';

    protected $description = 'Decide a SEPA Direct Debit, SWIFT or T2 payment through Finventi';

    public function handle(): int
    {
        $action = (string) $this->argument('action');
        if (! in_array($action, self::ACTIONS, true)) {
            $this->error('The action must be one of ' . implode(', ', self::ACTIONS) . '.');

            return self::FAILURE;
        }

        $operator = UserBlockCommand::operator((string) $this->option('operator-email'));
        if ($operator === null) {
            $this->error('--operator-email must name an admin.');

            return self::FAILURE;
        }

        $payment = SepaPayment::query()->where('uuid', (string) $this->argument('payment'))->first();
        if (! $payment instanceof SepaPayment) {
            $this->error('No payment has this id.');

            return self::FAILURE;
        }

        $reason = strtoupper(trim((string) $this->option('reason')));
        $note = (string) $this->option('note');

        try {
            match ($action) {
                'reverse'     => $this->laravel->make(FinventiDirectDebitCollections::class)->reverse($payment, $reason, $operator),
                'refund'      => $this->laravel->make(FinventiDirectDebitDebits::class)->refund($payment, $reason, $operator),
                'decide-held' => $this->laravel->make(FinventiSwiftPayments::class)->decideHeld($payment, (string) $this->option('outcome'), $operator, $note),
                'return'      => $this->laravel->make(FinventiReceivedCredits::class)->returnCredited($payment, $reason, $note !== '' ? $note : null, $operator),
                'release'     => $this->laravel->make(FinventiReceivedCredits::class)->release($payment, $operator, $note),
            };
        } catch (SepaOperatorRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (SepaPaymentRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Done. The payment is now ' . $payment->refresh()->status->value . '.');

        return self::SUCCESS;
    }
}

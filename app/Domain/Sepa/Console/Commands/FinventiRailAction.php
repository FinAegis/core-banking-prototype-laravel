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
use App\Domain\Sepa\Services\SepaApprovals;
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
 * - release:      credit a frozen SWIFT or T2 payment, or the frozen money of a
 *                 settled collection, after compliance cleared it;
 * - reject:       reject a submitted SWIFT transfer or collection that Finventi
 *                 does not have (a transfer is refunded once), or close a
 *                 reversal with an unclear answer that Finventi does not have.
 */
final class FinventiRailAction extends Command
{
    private const array ACTIONS = ['reverse', 'refund', 'decide-held', 'return', 'release', 'reject'];

    protected $signature = 'sepa:finventi-rail-action
                            {action : reverse, refund, decide-held, return, release or reject}
                            {payment : The payment id (uuid)}
                            {--reason= : The reason code for reverse, refund and return}
                            {--outcome= : sent or rejected, for decide-held}
                            {--note= : What was checked; required for decide-held, release and reject}
                            {--authorisation= : The number of the authorisation from the authority, needed to release money whose freeze was confirmed}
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
        $authorisation = $action === 'release' && $this->option('authorisation') !== null ? (string) $this->option('authorisation') : null;

        // Releasing frozen money and sending a held transfer are only requested
        // here: a second administrator approves them in the admin panel.
        $needs = match (true) {
            $action === 'release'                                            => SepaApprovals::RELEASE_FROZEN,
            $action === 'decide-held' && $this->option('outcome') === 'sent' => SepaApprovals::SEND_HELD,
            default                                                          => null,
        };
        if ($needs !== null && SepaApprovals::required()) {
            try {
                $approval = $this->laravel->make(SepaApprovals::class)->request($needs, $payment, $note, $operator, SepaApprovals::VIA_CONSOLE, $authorisation);
            } catch (SepaOperatorRefused $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
            $this->info("The decision waits for a second approval (request {$approval->uuid}). " . SepaApprovals::CONSOLE_TEXT);

            return self::SUCCESS;
        }

        try {
            match ($action) {
                'reverse'     => $this->laravel->make(FinventiDirectDebitCollections::class)->reverse($payment, $reason, $operator),
                'refund'      => $this->laravel->make(FinventiDirectDebitDebits::class)->refund($payment, $reason, $operator),
                'decide-held' => $this->laravel->make(FinventiSwiftPayments::class)->decideHeld($payment, (string) $this->option('outcome'), $operator, $note),
                'return'      => $this->laravel->make(FinventiReceivedCredits::class)->returnCredited($payment, $reason, $note !== '' ? $note : null, $operator),
                'reject'      => FinventiDirectDebitCollections::isCollection($payment)
                    ? $this->laravel->make(FinventiDirectDebitCollections::class)->reject($payment, $operator, $note)
                    : $this->laravel->make(FinventiSwiftPayments::class)->reject($payment, $operator, $note),
                'release' => FinventiDirectDebitCollections::isCollection($payment)
                    ? $this->laravel->make(FinventiDirectDebitCollections::class)->release($payment, $operator, $note)
                    : $this->laravel->make(FinventiReceivedCredits::class)->release($payment, $operator, $note, null, $authorisation),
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

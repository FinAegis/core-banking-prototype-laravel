<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Finventi\FinventiAccountRegistry;
use App\Domain\Sepa\Finventi\FinventiCancellationSync;
use App\Domain\Sepa\Finventi\FinventiIncomingPoll;
use App\Domain\Sepa\Finventi\FinventiSigning;
use App\Domain\Sepa\Finventi\FinventiStatusSync;
use App\Domain\Sepa\Models\SepaPayment;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The fallback for missed Finventi webhooks, run every minute.
 *
 * Each outgoing payment that has no final status after a while is looked up
 * at Finventi and its status applied. An ordinary transfer Finventi never
 * received is sent again with its original idempotency key (see
 * FinventiStatusSync::refreshOutgoing). The command then reads the list of
 * received payments and returns, so that a payment whose webhook never
 * arrived is still credited (see FinventiIncomingPoll). Last, an instant
 * payment we accepted but that Finventi has not reported as completed for
 * a while is read again, and goes to the operator if it still has not
 * settled. Recalls whose status has not changed for a while are read again
 * too (see FinventiCancellationSync::refresh), and when account registration
 * is on, new SEPA IBANs are registered (see FinventiAccountRegistry).
 *
 * Returns at once unless SEPA runs on the Finventi transport.
 */
final class SyncFinventiPayments extends Command
{
    private const int BATCH = 200;

    /** The format of metadata.finventi_checked_at. It sorts in time order as text. */
    private const string CHECKED_FORMAT = 'Y-m-d\TH:i:s\Z';

    protected $signature = 'sepa:finventi-sync';

    protected $description = 'Ask Finventi for the status of SEPA payments that have no final answer yet, and for received payments';

    public function handle(): int
    {
        if (! (bool) config('sepa.enabled', false) || config('sepa.transport') !== 'finventi') {
            return self::SUCCESS;
        }

        $this->syncOutgoing();
        $this->syncIncoming();
        $this->checkAcceptedInstants();
        $this->cancelOverdueInstants();
        $this->syncRecalls();
        $this->registerAccounts();

        return self::SUCCESS;
    }

    /**
     * The payments due are chosen in the database: those never checked come
     * first, then those checked longest ago, and those checked recently are
     * left out. So every waiting payment is reached in turn, however many
     * there are.
     */
    private function syncOutgoing(): void
    {
        $sync = $this->laravel->make(FinventiStatusSync::class);
        $after = max(30, (int) config('sepa.finventi.sync_after_seconds', 120));
        $recent = now()->subSeconds($after)->utc()->format(self::CHECKED_FORMAT);
        $checked = 0;
        $failed = 0;

        $due = SepaPayment::query()
            ->where('direction', SepaDirection::Outgoing->value)
            ->whereIn('status', [SepaPaymentStatus::Submitted->value, SepaPaymentStatus::Unknown->value])
            ->where('created_at', '<=', now()->subSeconds($after))
            ->whereNested(fn (QueryBuilder $query) => $query
                ->whereNull('metadata->finventi_checked_at')
                ->orWhere('metadata->finventi_checked_at', '<=', $recent))
            ->orderBy('metadata->finventi_checked_at')
            ->orderBy('id')
            ->limit(max(1, (int) config('sepa.finventi.sync_batch_size', self::BATCH)))
            ->get();

        foreach ($due as $payment) {
            $payment->mergeMetadata(['finventi_checked_at' => now()->utc()->format(self::CHECKED_FORMAT)]);
            $checked++;

            try {
                $sync->refreshOutgoing($payment, resend: true);
            } catch (Throwable $e) {
                $failed++;
                Log::warning('SEPA: the Finventi status of a payment could not be read.', [
                    'sepa_payment' => $payment->uuid,
                    'error'        => mb_substr($e->getMessage(), 0, 300),
                ]);
            }
        }

        $this->line("Checked {$checked} payments at Finventi; {$failed} could not be read.");
    }

    private function syncIncoming(): void
    {
        try {
            $applied = $this->laravel->make(FinventiIncomingPoll::class)->run();
            $this->line("Read {$applied} received payments from Finventi.");
        } catch (Throwable $e) {
            Log::warning('SEPA: the list of payments received through Finventi could not be read.', [
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);
        }
    }

    private function checkAcceptedInstants(): void
    {
        try {
            $this->laravel->make(FinventiStatusSync::class)->checkAcceptedInstants();
        } catch (Throwable $e) {
            Log::warning('SEPA: the accepted Finventi instant payments could not be checked.', [
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);
        }
    }

    private function cancelOverdueInstants(): void
    {
        try {
            $this->laravel->make(FinventiSigning::class)->cancelOverdueInstants();
        } catch (Throwable $e) {
            Log::warning('SEPA: the overdue Finventi instant payments held for a signature could not be checked.', [
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);
        }
    }

    private function syncRecalls(): void
    {
        try {
            $this->laravel->make(FinventiCancellationSync::class)->refresh();
        } catch (Throwable $e) {
            Log::warning('SEPA: the Finventi recalls could not be checked.', [
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);
        }
    }

    private function registerAccounts(): void
    {
        if (! FinventiAccountRegistry::isEnabled()) {
            return;
        }

        try {
            $counts = $this->laravel->make(FinventiAccountRegistry::class)->registerNew();
            $this->line("Registered {$counts['registered']} accounts at Finventi; {$counts['pending']} to try again, {$counts['failed']} refused.");
        } catch (Throwable $e) {
            Log::warning('SEPA: new accounts could not be registered with Finventi.', [
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);
        }
    }
}

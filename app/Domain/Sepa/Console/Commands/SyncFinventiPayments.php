<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Finventi\FinventiStatusSync;
use App\Domain\Sepa\Models\SepaPayment;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The fallback for missed Finventi webhooks. Each outgoing payment that has
 * no final status after a while is looked up at Finventi and its status
 * applied. An ordinary transfer Finventi never received is sent again with
 * its original idempotency key (see FinventiStatusSync::refreshOutgoing).
 * Returns at once unless SEPA runs on the Finventi transport.
 */
final class SyncFinventiPayments extends Command
{
    private const int BATCH = 200;

    protected $signature = 'sepa:finventi-sync';

    protected $description = 'Ask Finventi for the status of SEPA payments that have no final answer yet';

    public function handle(): int
    {
        if (! (bool) config('sepa.enabled', false) || config('sepa.transport') !== 'finventi') {
            return self::SUCCESS;
        }

        $sync = $this->laravel->make(FinventiStatusSync::class);
        $after = max(30, (int) config('sepa.finventi.sync_after_seconds', 120));
        $checked = 0;
        $failed = 0;

        $due = SepaPayment::query()
            ->where('direction', SepaDirection::Outgoing->value)
            ->whereIn('status', [SepaPaymentStatus::Submitted->value, SepaPaymentStatus::Unknown->value])
            ->where('created_at', '<=', now()->subSeconds($after))
            ->orderBy('id')
            ->limit(self::BATCH)
            ->get();

        foreach ($due as $payment) {
            $last = $payment->metadata['finventi_checked_at'] ?? null;
            if (is_string($last) && Carbon::parse($last)->addSeconds($after)->isFuture()) {
                continue;
            }

            $payment->mergeMetadata(['finventi_checked_at' => now()->toIso8601String()]);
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

        return self::SUCCESS;
    }
}

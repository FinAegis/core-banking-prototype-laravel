<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use App\Domain\Sepa\Services\SepaPaymentService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Finds SEPA payments a person must look at:
 * - a payment we sent that is still pending after its debit was booked
 *   (it is never sent again on its own);
 * - a rejected or returned payment without its refund (booked here; a case
 *   opens only if booking fails);
 * - an instant payment that stayed unknown for too long.
 */
final class ScanExceptions extends Command
{
    protected $signature = 'sepa:scan-exceptions';

    protected $description = 'Scan SEPA payments for the operator exception queue';

    public function handle(SepaPaymentService $payments, SepaExceptionQueue $queue): int
    {
        if (! (bool) config('sepa.enabled', false)) {
            return self::SUCCESS;
        }

        $outgoing = SepaPayment::query()->where('direction', SepaDirection::Outgoing->value);

        $stuckBefore = now()->subMinutes((int) config('sepa.exceptions.stuck_pending_minutes', 15));
        foreach ((clone $outgoing)->where('status', SepaPaymentStatus::Pending->value)->where('created_at', '<=', $stuckBefore)->get() as $payment) {
            if ($payments->hasDebit($payment)) {
                $queue->open('stuck_pending', $payment, ['created_at' => $payment->created_at->toIso8601String()]);
            }
        }

        $finished = [SepaPaymentStatus::Rejected->value, SepaPaymentStatus::Returned->value];
        foreach ((clone $outgoing)->whereIn('status', $finished)->get() as $payment) {
            if ($payments->hasRefund($payment) || ! $payments->hasDebit($payment)) {
                continue;
            }

            try {
                $payments->ensureRefund($payment);
            } catch (Throwable $e) {
                $queue->open('refund_missing', $payment, ['error' => mb_substr($e->getMessage(), 0, 500)]);
            }
        }

        $unknownBefore = now()->subHours((int) config('sepa.exceptions.unknown_hours', 1));
        $unknown = (clone $outgoing)->where('scheme', SepaScheme::SctInst->value)->where('status', SepaPaymentStatus::Unknown->value)->get();
        foreach ($unknown as $payment) {
            $since = $payment->metadata['unknown_since'] ?? null;
            $since = is_string($since) ? Carbon::parse($since) : $payment->updated_at;

            if ($since !== null && $since->lessThan($unknownBefore)) {
                $queue->open('unknown_overdue', $payment, ['unknown_since' => $since->toIso8601String()]);
            }
        }

        return self::SUCCESS;
    }
}

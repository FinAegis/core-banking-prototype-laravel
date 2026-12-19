<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\HeldPaymentDeadlines;
use App\Domain\Sepa\Services\SanctionsFreeze;
use App\Domain\Sepa\Services\SanctionsReports;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Domain\Sepa\Services\SepaReconciliationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Finds SEPA payments a person must look at:
 * - a payment we sent that is still pending after its debit was booked
 *   (it is never sent again on its own);
 * - a rejected or returned payment changed in the last days without its
 *   refund (booked here; a case opens only if booking fails);
 * - an instant payment that stayed unknown for too long;
 * - a payment held after a sanctions hit whose case was never opened (a
 *   crash between the debit and the case).
 *
 * A stuck or unknown payment gets one case: once the operator closed it,
 * the scan does not open it again.
 */
final class ScanExceptions extends Command
{
    protected $signature = 'sepa:scan-exceptions';

    protected $description = 'Scan SEPA payments for the operator exception queue';

    public function handle(SepaPaymentService $payments, SepaExceptionQueue $queue, SepaReconciliationService $reconciliation, SanctionsFreeze $freeze, HeldPaymentDeadlines $deadlines, SanctionsReports $reports): int
    {
        if (! (bool) config('sepa.enabled', false)) {
            return self::SUCCESS;
        }

        try {
            // A confirmed sanctions customer stays frozen on every channel.
            $freeze->enforceAll();

            $outgoing = SepaPayment::query()->where('direction', SepaDirection::Outgoing->value);

            $stuckBefore = now()->subMinutes((int) config('sepa.exceptions.stuck_pending_minutes', 15));
            foreach ((clone $outgoing)->where('status', SepaPaymentStatus::Pending->value)->where('updated_at', '<=', $stuckBefore)->lazyById(200) as $payment) {
                if ($payments->hasDebit($payment)) {
                    $queue->openOnce('stuck_pending', $payment, ['created_at' => $payment->created_at->toIso8601String()]);
                }
            }

            foreach ((clone $outgoing)->where('status', SepaPaymentStatus::Held->value)->lazyById(200) as $payment) {
                $hit = $payment->metadata['screening_hit'] ?? [];
                $queue->openOnce('screening_hit', $payment, [
                    'direction'    => 'outgoing',
                    'user_id'      => $payment->user_id,
                    'account_uuid' => $payment->account_uuid,
                    'name'         => $payment->creditor_name,
                    'iban'         => $payment->creditor_iban,
                    'amount'       => bcdiv((string) $payment->amount_cents, '100', 2),
                    'list'         => is_array($hit) ? ($hit['list'] ?? null) : null,
                    'matched_name' => is_array($hit) ? ($hit['matched_name'] ?? null) : null,
                    'via'          => is_array($hit) ? ($hit['via'] ?? null) : null,
                ]);
            }

            $finished = [SepaPaymentStatus::Rejected->value, SepaPaymentStatus::Returned->value];
            $recent = now()->subDays((int) config('sepa.exceptions.refund_scan_days', 7));
            foreach ((clone $outgoing)->whereIn('status', $finished)->where('updated_at', '>=', $recent)->lazyById(200) as $payment) {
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
            $unknown = (clone $outgoing)->where('scheme', SepaScheme::SctInst->value)->where('status', SepaPaymentStatus::Unknown->value)->lazyById(200);
            foreach ($unknown as $payment) {
                $since = $payment->metadata['unknown_since'] ?? null;
                $since = is_string($since) ? Carbon::parse($since) : $payment->updated_at;

                if ($since !== null && $since->lessThan($unknownBefore)) {
                    $queue->openOnce('unknown_overdue', $payment, ['unknown_since' => $since->toIso8601String()]);
                }
            }

            $reconciliation->flagIncomplete();

            // A check that waits too long is escalated, and the customer is told
            // (legal review point S2). The held cases above are open by now.
            $deadlines->run();
        } finally {
            // Every sanctions hold gets a report task with its due time, and
            // the on-call person is paged (legal review points M4 and S7),
            // even when an earlier step failed.
            $reports->run();
        }

        return self::SUCCESS;
    }
}

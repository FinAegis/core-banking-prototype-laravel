<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\SepaPaymentService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Instant payments that got no final answer within the time limit become
 * unknown, and the system is asked for their status. Unknown payments are
 * asked again when the last inquiry is older than a minute.
 */
final class CheckInstantDeadlines extends Command
{
    private const int REASK_SECONDS = 60;

    protected $signature = 'sepa:instant-deadlines';

    protected $description = 'Move unanswered SEPA instant payments to unknown and ask for their status';

    public function handle(SepaPaymentService $payments): int
    {
        if (! (bool) config('sepa.enabled', false)) {
            return self::SUCCESS;
        }

        $grace = (int) config('sepa.instant.grace_seconds', 5);
        $timeout = (int) config('sepa.instant.timeout_seconds', 10);
        $moved = 0;
        $asked = 0;

        $overdue = $this->instant(SepaPaymentStatus::Submitted)
            ->where('created_at', '<=', now()->subSeconds($timeout + $grace))
            ->get();

        foreach ($overdue as $payment) {
            // A payment the system holds for a second signature was never
            // sent, so there is nothing to ask about. The Finventi sync
            // cancels and refunds it once its time is up.
            if (($payment->metadata['awaiting_signature'] ?? null) === true) {
                continue;
            }

            $deadline = $payment->metadata['instant_deadline_at'] ?? null;
            $due = is_string($deadline) ? Carbon::parse($deadline)->addSeconds($grace) : $payment->created_at->copy()->addSeconds($timeout + $grace);

            if ($due->lessThanOrEqualTo(now()) && $payments->markUnknown($payment)) {
                $moved++;
            }
        }

        foreach ($this->instant(SepaPaymentStatus::Unknown)->get() as $payment) {
            $last = $payment->metadata['last_inquiry_at'] ?? null;

            if (! is_string($last) || Carbon::parse($last)->addSeconds(self::REASK_SECONDS)->lessThanOrEqualTo(now())) {
                $payments->inquire($payment);
                $asked++;
            }
        }

        $this->line("Moved {$moved} instant payments to unknown; asked again about {$asked}.");

        return self::SUCCESS;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<SepaPayment>
     */
    private function instant(SepaPaymentStatus $status): \Illuminate\Database\Eloquent\Builder
    {
        return SepaPayment::query()
            ->where('direction', SepaDirection::Outgoing->value)
            ->where('scheme', SepaScheme::SctInst->value)
            ->where('status', $status->value)
            ->orderBy('id');
    }
}

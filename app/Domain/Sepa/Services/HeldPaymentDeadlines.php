<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Finventi\Rails\TargetCalendar;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Models\User;
use App\Notifications\SepaCheckTakingLonger;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Time limits for a payment held or frozen by a check (legal review of
 * 2026-12-18, point S2). The Bank of Lithuania expects a typical check to
 * take no more than three days, and the customer to be kept informed when it
 * takes longer. The time is counted from the opening of the payment's
 * sanctions case, in TARGET working days, to the same time of day.
 *
 * - After the first limit (one working day), the case is escalated once: a
 *   note on the case and a warning in the log.
 * - After the second limit (three working days), an alert is raised once and
 *   the customer gets one email that the check is taking longer. It never
 *   names the reason (point S1). A failed email is tried at the next scan.
 *
 * Runs in sepa:scan-exceptions, every five minutes.
 */
final class HeldPaymentDeadlines
{
    /** Statuses in which the money waits for the check. */
    private const array WAITING = [SepaPaymentStatus::Held, SepaPaymentStatus::Frozen, SepaPaymentStatus::Received];

    public function __construct(
        private readonly SepaExceptionQueue $exceptions,
    ) {
    }

    public static function escalateAfter(): int
    {
        return max(1, (int) config('sepa.exceptions.check_escalate_working_days', 1));
    }

    public static function alertAfter(): int
    {
        return max(self::escalateAfter(), (int) config('sepa.exceptions.check_alert_working_days', 3));
    }

    /**
     * How many working days have passed since the moment, each counted at
     * the same time of day.
     */
    public static function workingDaysSince(DateTimeInterface $since, ?DateTimeInterface $now = null): int
    {
        $now = CarbonImmutable::instance($now ?? now());
        $deadline = CarbonImmutable::instance($since);
        $days = 0;
        while ($days < 400) {
            $deadline = self::nextWorkingDay($deadline);
            if ($deadline->gt($now)) {
                break;
            }
            $days++;
        }

        return $days;
    }

    /**
     * Whether the check of this payment has passed the second limit with no
     * decision. The payment page then tells the customer.
     */
    public function takingLonger(SepaPayment $payment): bool
    {
        $case = $this->openCase($payment);

        return $case !== null && $case->created_at !== null && self::workingDaysSince($case->created_at) >= self::alertAfter();
    }

    /**
     * @return array{escalated: int, alerted: int, told: int}
     */
    public function run(): array
    {
        $counts = ['escalated' => 0, 'alerted' => 0, 'told' => 0];

        SepaException::query()
            ->where('type', 'screening_hit')
            ->where('status', SepaException::OPEN)
            ->whereNotNull('sepa_payment_id')
            ->with('payment')
            ->chunkById(200, function ($cases) use (&$counts): void {
                foreach ($cases as $case) {
                    $payment = $case->payment;
                    if (! $payment instanceof SepaPayment || ! self::waiting($payment) || $case->created_at === null) {
                        continue;
                    }

                    $days = self::workingDaysSince($case->created_at);
                    $details = (array) $case->details;

                    if ($days >= self::escalateAfter() && ! isset($details['escalated_at'])) {
                        $details['escalated_at'] = now()->toIso8601String();
                        $this->save($case, $details, sprintf(
                            'This check has been open for more than %s. Decide it today, or write down here why it takes longer.',
                            self::escalateAfter() === 1 ? 'one working day' : self::escalateAfter() . ' working days',
                        ));
                        Log::warning('SEPA: a payment has waited for its check for more than the first limit.', ['case' => $case->uuid, 'working_days' => $days]);
                        $counts['escalated']++;
                    }

                    if ($days < self::alertAfter()) {
                        continue;
                    }

                    if (! isset($details['alerted_at'])) {
                        $details['alerted_at'] = now()->toIso8601String();
                        $this->save($case, $details, sprintf(
                            'This check has been open for more than %d working days. The Bank of Lithuania expects a typical check to take no more than three days. The customer is told that it takes longer.',
                            self::alertAfter(),
                        ));
                        Log::critical('SEPA: a payment has waited for its check for more than three working days. Decide the case in the exception queue.', ['case' => $case->uuid, 'working_days' => $days]);
                        $counts['alerted']++;
                    }

                    if (isset($details['customer_told_at']) || isset($details['customer_not_told_at'])) {
                        continue;
                    }
                    $customer = $payment->user_id !== null ? User::query()->find($payment->user_id) : null;
                    if ($customer instanceof User && self::writtenToDirectly($customer)) {
                        $details['customer_not_told_at'] = now()->toIso8601String();
                        $this->save($case, $details, 'The customer was not emailed, because their access is blocked. The compliance officer writes to them directly.');

                        continue;
                    }
                    if ($this->tell($payment, $customer)) {
                        $details['customer_told_at'] = now()->toIso8601String();
                        $this->save($case, $details, null);
                        $counts['told']++;
                    }
                }
            });

        return $counts;
    }

    private static function waiting(SepaPayment $payment): bool
    {
        return in_array($payment->status, self::WAITING, true) && ! isset($payment->metadata['freeze_decision']);
    }

    private function openCase(SepaPayment $payment): ?SepaException
    {
        if (! self::waiting($payment)) {
            return null;
        }

        return SepaException::query()
            ->where('sepa_payment_id', $payment->id)
            ->where('type', 'screening_hit')
            ->where('status', SepaException::OPEN)
            ->orderBy('id')
            ->first();
    }

    /**
     * A blocked customer, or one confirmed as the listed person, cannot open
     * the payment page and is not told that the check goes on. The
     * compliance officer writes to them directly.
     */
    private static function writtenToDirectly(User $customer): bool
    {
        return $customer->isBlocked()
            || SepaCustomerScreening::query()->where('user_id', $customer->id)->whereNotNull('confirmed_at')->exists();
    }

    private function tell(SepaPayment $payment, ?User $customer): bool
    {
        if (! $customer instanceof User) {
            // Nobody to tell: counted as told, so it is not tried again.
            return true;
        }

        try {
            $customer->notify(new SepaCheckTakingLonger($payment));

            return true;
        } catch (Throwable $e) {
            Log::error('SEPA: the email that a check takes longer could not be sent. It is tried again at the next scan.', [
                'payment' => $payment->uuid,
                'error'   => mb_substr($e->getMessage(), 0, 300),
            ]);

            return false;
        }
    }

    /**
     * @param array<string, mixed> $details
     */
    private function save(SepaException $case, array $details, ?string $note): void
    {
        $case->forceFill(['details' => $details])->save();
        if ($note !== null) {
            $this->exceptions->note($case, trim(((string) $case->note) . "\n" . $note));
        }
    }

    private static function nextWorkingDay(CarbonImmutable $from): CarbonImmutable
    {
        $next = $from->addDay();
        while (! TargetCalendar::isBusinessDay($next)) {
            $next = $next->addDay();
        }

        return $next;
    }
}

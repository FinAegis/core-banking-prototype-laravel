<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Asset\Models\Asset;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SepaSanctionsReport;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Report tasks for sanctions holds (legal review of 2026-12-18, points M4
 * and S7). The Financial Crime Investigation Service must be told within two
 * working days after the disposal of funds is suspended, and without delay
 * when a frozen account receives money.
 *
 * - Every sanctions case of a payment or a customer gets one task, from the
 *   moment the case opened: a hold while a check is open may already count
 *   as a suspension. It is due at the end of the second Lithuanian working
 *   day after that day (one day for money for a confirmed customer).
 * - On the morning of the last working day before the due time the task is
 *   escalated once, and once more when it is overdue. Both page the on-call
 *   person, and so does a new customer hit.
 * - A task closes by itself when the check found no match and the money was
 *   released (unless SEPA_REPORT_CLOSE_WHEN_CLEARED is false). Otherwise the
 *   compliance officer records the report, or closes it with a reason.
 *
 * Runs in sepa:scan-exceptions, every five minutes.
 */
final class SanctionsReports
{
    /** The case types of a sanctions hold. */
    public const array CASE_TYPES = ['screening_hit', CustomerScreening::CASE_TYPE];

    public const string ADMIN_PATH = 'admin/sepa-sanctions-reports';

    private const string QUEUE_PATH = 'admin/sepa-exceptions';

    public function __construct(
        private readonly SepaOnCall $onCall,
    ) {
    }

    public static function dueDays(): int
    {
        return max(1, (int) config('sepa.reports.due_working_days', 2));
    }

    public static function creditDueDays(): int
    {
        return max(1, (int) config('sepa.reports.credit_due_working_days', 1));
    }

    /**
     * Only an administrator with the compliance officer role handles the
     * reports: the same people who approve a release.
     */
    public static function assertOfficer(User $operator): void
    {
        SepaExceptionQueue::assertAdmin($operator);
        if (! SepaApprovals::canApprove($operator)) {
            throw new SepaOperatorRefused('Only an administrator with the compliance officer role handles sanctions reports.');
        }
    }

    /**
     * @return array{opened: int, frozen: int, closed: int, escalated: int, overdue: int}
     */
    public function run(): array
    {
        $counts = ['opened' => 0, 'frozen' => 0, 'closed' => 0, 'escalated' => 0, 'overdue' => 0];

        $cases = SepaException::query()
            ->whereIn('type', self::CASE_TYPES)
            ->where(fn ($query) => $query->where('status', SepaException::OPEN)->orWhere('created_at', '>=', now()->subDay()))
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('sepa_sanctions_reports')->whereColumn('sepa_sanctions_reports.exception_id', 'sepa_exceptions.id'))
            ->orderBy('id')
            ->get();
        foreach ($cases as $case) {
            if ($this->openFor($case) instanceof SepaSanctionsReport) {
                $counts['opened']++;
            }
        }

        $customers = SepaSanctionsReport::query()->where('kind', SepaSanctionsReport::KIND_CUSTOMER_HIT)->whereNull('frozen_at')->whereNotNull('user_id')->get();
        foreach ($customers as $report) {
            $confirmed = SepaCustomerScreening::query()->where('user_id', $report->user_id)->value('confirmed_at');
            if ($confirmed === null) {
                continue;
            }
            $kept = SepaSanctionsReport::query()->whereKey($report->id)->whereNull('frozen_at')->update([
                'frozen_at'         => $confirmed,
                'amounts_at_freeze' => json_encode($this->balances((int) $report->user_id)),
            ]);
            if ($kept === 1) {
                $counts['frozen']++;
            }
        }

        foreach (SepaSanctionsReport::query()->where('status', SepaSanctionsReport::OPEN)->orderBy('id')->get() as $report) {
            if ((bool) config('sepa.reports.close_when_cleared', true) && $this->closeIfCleared($report)) {
                $counts['closed']++;

                continue;
            }
            if ($report->due_at->lt(now())) {
                if ($this->markOnce($report, 'overdue_at', 'The report was due on ' . self::when($report->due_at) . ' and is overdue. Report it now, or close the task with the reason why no report is needed.')) {
                    SepaSanctionsReport::query()->whereKey($report->id)->whereNull('escalated_at')->update(['escalated_at' => now()]);
                    $this->onCall->page('A sanctions report is overdue. It was due on ' . self::when($report->due_at) . '. Report task ' . $report->uuid . '.', self::ADMIN_PATH);
                    $counts['overdue']++;
                }

                continue;
            }
            if ($report->escalate_at->lte(now()) && $this->markOnce($report, 'escalated_at', 'The report is due on ' . self::when($report->due_at) . '. Record it here when it is sent.')) {
                $this->onCall->page(($report->kind === SepaSanctionsReport::KIND_FROZEN_CREDIT
                    ? 'Money arrived for a customer who is frozen under sanctions. The authority must be told without delay. '
                    : 'A sanctions report is due soon. ') . 'It is due on ' . self::when($report->due_at) . '. Report task ' . $report->uuid . '.', self::ADMIN_PATH);
                $counts['escalated']++;
            }
        }

        return $counts;
    }

    /**
     * Open the task of one sanctions case. Returns null when it exists.
     */
    public function openFor(SepaException $case): ?SepaSanctionsReport
    {
        $payment = $case->sepa_payment_id !== null ? SepaPayment::query()->find($case->sepa_payment_id) : null;
        $details = (array) $case->details;
        $userId = $case->user_id ?? $payment->user_id ?? (is_int($details['user_id'] ?? null) ? $details['user_id'] : null);
        $started = CarbonImmutable::instance($case->created_at ?? now());

        $kind = SepaSanctionsReport::KIND_PAYMENT_HOLD;
        if ($case->type === CustomerScreening::CASE_TYPE) {
            $kind = SepaSanctionsReport::KIND_CUSTOMER_HIT;
        } elseif ($userId !== null) {
            $confirmed = SepaCustomerScreening::query()->where('user_id', $userId)->value('confirmed_at');
            if ($confirmed !== null && CarbonImmutable::parse((string) $confirmed)->lte($started)) {
                $kind = SepaSanctionsReport::KIND_FROZEN_CREDIT;
            }
        }
        $days = $kind === SepaSanctionsReport::KIND_FROZEN_CREDIT ? self::creditDueDays() : self::dueDays();

        try {
            $report = SepaSanctionsReport::query()->create([
                'uuid'             => (string) Str::uuid(),
                'kind'             => $kind,
                'exception_id'     => $case->id,
                'sepa_payment_id'  => $payment?->id,
                'user_id'          => $userId,
                'status'           => SepaSanctionsReport::OPEN,
                'started_at'       => $started->utc(),
                'due_at'           => LithuanianCalendar::endOfWorkingDay($started, $days),
                'escalate_at'      => LithuanianCalendar::morningOfWorkingDay($started, $days - 1),
                'amounts_at_start' => $payment instanceof SepaPayment
                    ? [['what' => 'payment', 'asset' => $payment->currency, 'amount' => bcdiv((string) $payment->amount_cents, '100', 2)]]
                    : ($userId !== null ? $this->balances($userId) : []),
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        if ($kind === SepaSanctionsReport::KIND_CUSTOMER_HIT) {
            $this->onCall->page('A customer matched an entry of the sanctions list. Review the case now in the SEPA exception queue. Report task ' . $report->uuid . '.', self::QUEUE_PATH);
        }

        return $report;
    }

    /**
     * Record that the report was sent, with the reference the authority gave.
     * It may also correct a report recorded before.
     */
    public function record(SepaSanctionsReport $report, User $operator, string $reference, ?string $amlReference, ?DateTimeInterface $reportedAt = null): void
    {
        self::assertOfficer($operator);
        $reference = trim($reference);
        if ($reference === '' || mb_strlen($reference) > 100) {
            throw new SepaOperatorRefused('Write the reference number the authority gave, in up to 100 characters.');
        }
        $amlReference = trim((string) $amlReference);
        if (mb_strlen($amlReference) > 100) {
            throw new SepaOperatorRefused('The reference of the anti-money-laundering report can have up to 100 characters.');
        }
        $reportedAt = CarbonImmutable::instance($reportedAt ?? now());
        if ($reportedAt->gt(now()->addMinute())) {
            throw new SepaOperatorRefused('The date of the report cannot be in the future.');
        }

        $previous = ['status' => $report->status, 'authority_reference' => $report->authority_reference];
        $report->forceFill([
            'status'               => SepaSanctionsReport::REPORTED,
            'reported_at'          => $reportedAt->utc(),
            'authority_reference'  => $reference,
            'aml_report_reference' => $amlReference !== '' ? $amlReference : null,
            'closed_by'            => $operator->id,
            'closed_at'            => now(),
            'notes'                => self::appended($report->notes, 'Reported to the authority on ' . self::when($reportedAt) . ' with the reference ' . $reference . '.'),
        ])->save();

        SepaExceptionQueue::audit($operator, 'sepa.sanctions_report_recorded', $report->payment, [
            'report_uuid'          => $report->uuid,
            'authority_reference'  => $reference,
            'aml_report_reference' => $report->aml_report_reference,
            'previous'             => $previous,
        ]);
    }

    /**
     * Close a task without a report, with the reason why none is needed.
     */
    public function close(SepaSanctionsReport $report, User $operator, string $reason): void
    {
        self::assertOfficer($operator);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 2000) {
            throw new SepaOperatorRefused('Write the reason why no report is needed, in up to 2000 characters.');
        }
        if ($report->status !== SepaSanctionsReport::OPEN) {
            throw new SepaOperatorRefused('Only a task that is still to report can be closed.');
        }

        $report->forceFill([
            'status'    => SepaSanctionsReport::NOT_NEEDED,
            'closed_by' => $operator->id,
            'closed_at' => now(),
            'notes'     => self::appended($report->notes, 'Closed without a report. ' . $reason),
        ])->save();

        SepaExceptionQueue::audit($operator, 'sepa.sanctions_report_closed', $report->payment, ['report_uuid' => $report->uuid, 'reason' => $reason]);
    }

    /**
     * The balance of each account of the customer.
     *
     * @return list<array{what: string, asset: string, amount: string}>
     */
    public function balances(int $userId): array
    {
        $user = User::query()->find($userId);
        if (! $user instanceof User) {
            return [];
        }
        $accounts = Account::query()->withoutGlobalScopes()->where('user_uuid', $user->uuid)->orderBy('id')->pluck('uuid')->map(fn ($uuid): string => (string) $uuid)->all();
        $rows = AccountBalance::query()->whereIn('account_uuid', $accounts)->orderBy('account_uuid')->orderBy('asset_code')->get();
        $precision = Asset::query()->whereIn('code', $rows->pluck('asset_code')->unique()->all())->pluck('precision', 'code');

        return array_values($rows->map(function (AccountBalance $row) use ($precision): array {
            $places = (int) ($precision[$row->asset_code] ?? 2);

            return [
                'what'   => (string) $row->account_uuid,
                'asset'  => (string) $row->asset_code,
                'amount' => bcdiv((string) $row->balance, bcpow('10', (string) $places), $places),
            ];
        })->all());
    }

    /** A moment in Vilnius time, as the deadlines are counted. */
    public static function when(DateTimeInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->setTimezone(LithuanianCalendar::ZONE)->format('j F Y \a\t H:i') . ' Vilnius time';
    }

    public static function appended(?string $notes, string $line): string
    {
        $stamp = now()->setTimezone(LithuanianCalendar::ZONE)->format('Y-m-d H:i');

        return mb_substr(ltrim(($notes ?? '') . "\n" . $stamp . ' ' . $line), -20000);
    }

    /**
     * Close a task whose check found no match and whose money went on as
     * usual. A rejected or returned payment keeps its task: an attempt by a
     * listed person may have to be reported.
     */
    private function closeIfCleared(SepaSanctionsReport $report): bool
    {
        $case = SepaException::query()->find($report->exception_id);
        if ($case instanceof SepaException && $case->status === SepaException::OPEN) {
            return false;
        }

        if ($report->sepa_payment_id !== null) {
            $payment = SepaPayment::query()->find($report->sepa_payment_id);
            $released = $payment instanceof SepaPayment && ! isset($payment->metadata['freeze_decision']) && match ($payment->direction) {
                SepaDirection::Incoming => $payment->status === SepaPaymentStatus::Credited,
                SepaDirection::Outgoing => in_array($payment->status, [SepaPaymentStatus::Pending, SepaPaymentStatus::Submitted, SepaPaymentStatus::Settled], true),
            };
            $text = 'The check found no match and the money was released. No report was needed.';
        } else {
            $row = $report->user_id !== null ? SepaCustomerScreening::query()->where('user_id', $report->user_id)->first() : null;
            $released = $row instanceof SepaCustomerScreening && $row->status !== SepaCustomerScreening::HIT && $row->confirmed_at === null;
            $text = 'The check found that the customer is not the listed person. No report was needed.';
        }
        if (! $released) {
            return false;
        }

        return SepaSanctionsReport::query()->whereKey($report->id)->where('status', SepaSanctionsReport::OPEN)->update([
            'status'    => SepaSanctionsReport::NOT_NEEDED,
            'closed_at' => now(),
            'notes'     => self::appended($report->notes, $text),
        ]) === 1;
    }

    /**
     * Set a once-only mark with a note. Returns false when another scan set
     * it first, so the on-call person is paged once.
     */
    private function markOnce(SepaSanctionsReport $report, string $column, string $note): bool
    {
        $notes = self::appended($report->notes, $note);
        $values = $column === 'overdue_at'
            ? ['overdue_at' => now(), 'notes' => $notes]
            : ['escalated_at' => now(), 'notes' => $notes];

        return SepaSanctionsReport::query()->whereKey($report->id)->whereNull($column)->where('status', SepaSanctionsReport::OPEN)->update($values) === 1;
    }
}

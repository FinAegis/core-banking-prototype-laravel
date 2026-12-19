<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Asset\Models\Asset;
use App\Domain\Compliance\Models\AuditLog;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaCustomerScreeningEvent;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SepaSanctionsReport;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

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

    /** Audit actions that release a held payment on a Finventi rail. */
    private const array RELEASES = ['sepa.finventi_received_released', 'sepa.finventi_collection_released', 'sepa.finventi_swift_held_sent'];

    /** More pages than this in one scan are sent as one page. */
    private const int PAGES_AT_ONCE = 3;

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
     * @return array{opened: int, frozen: int, closed: int, escalated: int, overdue: int, paged: int}
     */
    public function run(): array
    {
        $counts = ['opened' => 0, 'frozen' => 0, 'closed' => 0, 'escalated' => 0, 'overdue' => 0, 'paged' => 0];

        // Open cases, cases of the last week (a case may open and close
        // while the scan was stopped), and any case whose money is still
        // held, such as one closed when its freeze was confirmed.
        $held = SepaPayment::query()->select('id')->whereIn('status', [SepaPaymentStatus::Frozen->value, SepaPaymentStatus::Held->value]);
        $cases = SepaException::query()
            ->whereIn('type', self::CASE_TYPES)
            ->where(fn ($query) => $query->where('status', SepaException::OPEN)
                ->orWhere('created_at', '>=', now()->subDays(7))
                ->orWhereIn('sepa_payment_id', $held))
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('sepa_sanctions_reports')->whereColumn('sepa_sanctions_reports.exception_id', 'sepa_exceptions.id'))
            ->orderBy('id')
            ->get();
        foreach ($cases as $case) {
            $this->guarded(function () use ($case, &$counts): void {
                if ($this->openFor($case) instanceof SepaSanctionsReport) {
                    $counts['opened']++;
                }
            });
        }

        $customers = SepaSanctionsReport::query()->where('kind', SepaSanctionsReport::KIND_CUSTOMER_HIT)->where('status', SepaSanctionsReport::OPEN)->whereNull('frozen_at')->whereNotNull('user_id')->get();
        foreach ($customers as $report) {
            $this->guarded(function () use ($report, &$counts): void {
                $confirmed = SepaCustomerScreening::query()->where('user_id', $report->user_id)->value('confirmed_at');
                // Only a confirmation after the hold started is this freeze.
                if ($confirmed === null || CarbonImmutable::parse((string) $confirmed)->lt($report->started_at)) {
                    return;
                }
                $kept = SepaSanctionsReport::query()->whereKey($report->id)->whereNull('frozen_at')->update([
                    'frozen_at'         => $confirmed,
                    'amounts_at_freeze' => json_encode($this->balances((int) $report->user_id)),
                ]);
                if ($kept === 1) {
                    $counts['frozen']++;
                }
            });
        }

        foreach (SepaSanctionsReport::query()->where('status', SepaSanctionsReport::OPEN)->orderBy('id')->get() as $report) {
            $this->guarded(function () use ($report, &$counts): void {
                if ((bool) config('sepa.reports.close_when_cleared', true) && $this->closeIfCleared($report)) {
                    $counts['closed']++;

                    return;
                }
                if ($report->due_at->lt(now())) {
                    $changed = $this->change($report, 'overdue_at', [
                        'overdue_at'   => now(),
                        'escalated_at' => $report->escalated_at ?? now(),
                    ], 'The report was due on ' . self::when($report->due_at) . ' and is overdue. Report it now, or close the task with the reason why no report is needed.', 'A sanctions report is overdue. It was due on ' . self::when($report->due_at) . '. The report task is ' . $report->uuid . '.');
                    if ($changed) {
                        $counts['overdue']++;
                    }

                    return;
                }
                if ($report->escalate_at->gt(now())) {
                    return;
                }
                $page = ($report->kind === SepaSanctionsReport::KIND_FROZEN_CREDIT
                    ? 'Money arrived for a customer who is frozen under sanctions. The authority must be told without delay. '
                    : 'A sanctions report is due soon. ') . 'It is due on ' . self::when($report->due_at) . '. The report task is ' . $report->uuid . '.';
                if ($this->change($report, 'escalated_at', ['escalated_at' => now()], 'The report is due on ' . self::when($report->due_at) . '. Record it here when it is sent.', $page)) {
                    $counts['escalated']++;
                }
            });
        }

        $counts['paged'] = $this->deliverPages();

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
            // Confirmed before the money came: the holder, or the owner of
            // the holder's business (point M5).
            $holder = User::query()->find($userId);
            $confirmed = $holder instanceof User ? CustomerScreening::blockingRow($holder)?->confirmed_at : null;
            if ($confirmed !== null && CarbonImmutable::instance($confirmed)->lte($started)) {
                $kind = SepaSanctionsReport::KIND_FROZEN_CREDIT;
            }
        }
        $days = $kind === SepaSanctionsReport::KIND_FROZEN_CREDIT ? self::creditDueDays() : self::dueDays();

        // A payment's amount does not change. A customer's balances are
        // the amounts held only while the hold is fresh; for an older hold
        // they are not known.
        $amounts = match (true) {
            $payment instanceof SepaPayment                     => [['what' => 'payment', 'asset' => $payment->currency, 'amount' => bcdiv((string) $payment->amount_cents, '100', 2)]],
            $userId !== null && $started->gte(now()->subHour()) => $this->balances($userId),
            default                                             => null,
        };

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
                'amounts_at_start' => $amounts,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        if ($kind === SepaSanctionsReport::KIND_CUSTOMER_HIT) {
            $report->forceFill(['page_pending' => 'A customer matched an entry of the sanctions list. Review the case now in the SEPA exception queue. The report task is ' . $report->uuid . '.'])->save();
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
        // A correction without a time keeps the time recorded before: it is
        // the proof that the deadline was met.
        $reportedAt = CarbonImmutable::instance($reportedAt ?? ($report->status === SepaSanctionsReport::REPORTED && $report->reported_at !== null ? $report->reported_at : now()));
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
        // The customer's accounts and every account of a business they own
        // (point M5), as SanctionsFreeze freezes them.
        $businesses = SepaBusinessCustomers::ownedBy($user)->pluck('id');
        $accounts = Account::query()->withoutGlobalScopes()
            ->where(fn ($query) => $query->where('user_uuid', $user->uuid)->orWhereIn('team_id', $businesses))
            ->orderBy('id')->pluck('uuid')->map(fn ($uuid): string => (string) $uuid)->all();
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
     * usual. Only positive evidence counts: a recorded release of the
     * payment, or a clearance of the customer that was never confirmed. A
     * task for money for a frozen customer, a task without a payment of
     * ours, and a rejected or returned payment keep their task, because an
     * attempt by a listed person may have to be reported.
     */
    private function closeIfCleared(SepaSanctionsReport $report): bool
    {
        if ($report->kind === SepaSanctionsReport::KIND_FROZEN_CREDIT || $report->frozen_at !== null) {
            return false;
        }
        $case = SepaException::query()->find($report->exception_id);
        if (! $case instanceof SepaException || $case->status === SepaException::OPEN) {
            return false;
        }

        if ($report->kind === SepaSanctionsReport::KIND_PAYMENT_HOLD) {
            $payment = $report->sepa_payment_id !== null ? SepaPayment::query()->find($report->sepa_payment_id) : null;
            if (! $payment instanceof SepaPayment || isset($payment->metadata['freeze_decision']) || ! $this->released($payment, $report->started_at)) {
                return false;
            }
            $text = 'The check found no match and the money was released. No report was needed.';
        } else {
            $row = $report->user_id !== null ? SepaCustomerScreening::query()->where('user_id', $report->user_id)->first() : null;
            $events = $report->user_id !== null
                ? SepaCustomerScreeningEvent::query()->where('user_id', $report->user_id)->where('created_at', '>=', $report->started_at)->pluck('event')->all()
                : [];
            $cleared = $row instanceof SepaCustomerScreening && $row->status !== SepaCustomerScreening::HIT && $row->confirmed_at === null;
            if (! $cleared || ! in_array('cleared', $events, true) || in_array('confirmed', $events, true)) {
                return false;
            }
            $text = 'The check found that the customer is not the listed person. No report was needed.';
        }

        return $this->change($report, 'closed_at', ['status' => SepaSanctionsReport::NOT_NEEDED, 'closed_at' => now()], $text, null);
    }

    /**
     * Whether an operator released the payment after the hold started: an
     * incoming payment credited or a held one sent.
     */
    private function released(SepaPayment $payment, DateTimeInterface $since): bool
    {
        $audits = AuditLog::query()
            ->where('auditable_type', SepaPayment::class)
            ->where('auditable_id', (string) $payment->id)
            ->whereIn('action', ['sepa.payment_decided', ...self::RELEASES])
            ->where('created_at', '>=', $since)
            ->get();

        foreach ($audits as $audit) {
            if ($audit->action !== 'sepa.payment_decided' || in_array(((array) $audit->metadata)['outcome'] ?? null, ['credited', 'sent'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Change an open task once, under its row lock: the column must still
     * be empty. The note is added to the notes as they are now, and a page
     * waits to be sent. Returns false when another scan changed it first.
     *
     * @param array{status?: string, closed_at?: mixed, escalated_at?: mixed, overdue_at?: mixed} $values
     */
    private function change(SepaSanctionsReport $report, string $emptyColumn, array $values, string $note, ?string $page): bool
    {
        return DB::transaction(function () use ($report, $emptyColumn, $values, $note, $page): bool {
            $row = SepaSanctionsReport::query()->whereKey($report->id)->lockForUpdate()->first();
            if (! $row instanceof SepaSanctionsReport || $row->status !== SepaSanctionsReport::OPEN || $row->getAttribute($emptyColumn) !== null) {
                return false;
            }
            $row->forceFill($values);
            $row->notes = self::appended($row->notes, $note);
            if ($page !== null) {
                $row->page_pending = $page;
            }
            $row->save();

            return true;
        });
    }

    /**
     * Send the pages that wait. Many at once become one page, so that a
     * first run on old cases does not flood the on-call person. A page that
     * could not be sent waits for the next scan.
     */
    private function deliverPages(): int
    {
        $waiting = SepaSanctionsReport::query()->whereNotNull('page_pending')->orderBy('id')->get(['id', 'page_pending']);
        if ($waiting->isEmpty()) {
            return 0;
        }

        if ($waiting->count() > self::PAGES_AT_ONCE) {
            if (! $this->onCall->page($waiting->count() . ' sanctions report tasks need action now. Open the SEPA sanctions reports page to see them.', self::ADMIN_PATH)) {
                return 0;
            }
            foreach ($waiting as $report) {
                SepaSanctionsReport::query()->whereKey($report->id)->where('page_pending', $report->page_pending)->update(['page_pending' => null]);
            }

            return 1;
        }

        $sent = 0;
        foreach ($waiting as $report) {
            if ($this->onCall->page((string) $report->page_pending, self::ADMIN_PATH)) {
                SepaSanctionsReport::query()->whereKey($report->id)->where('page_pending', $report->page_pending)->update(['page_pending' => null]);
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * One task that fails is logged and skipped, so the others go on.
     */
    private function guarded(callable $step): void
    {
        try {
            $step();
        } catch (Throwable $e) {
            Log::error('A SEPA sanctions report task could not be updated.', ['error' => $e->getMessage()]);
        }
    }
}

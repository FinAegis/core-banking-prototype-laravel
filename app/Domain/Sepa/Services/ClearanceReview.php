<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Sepa\Models\SepaApproval;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaCustomerScreeningEvent;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaScreeningClearance;
use App\Domain\Sepa\Screening\ListEntryFingerprints;
use App\Domain\Sepa\Screening\ScreeningClearances;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * The review of the allow-list (legal review of 2026-12-18, point M7). A
 * clearance is suspended when its list entry changed (a name, an alias, a
 * birth date or an amendment) and when its yearly review is overdue. A case
 * tells an operator to review it, thirty days before the yearly date too.
 * A suspended customer is screened again at once; another party hits again
 * at their next payment. Renewing a clearance needs the second approval.
 *
 * Runs after every list import that changed the list, and every day
 * (sepa:review-clearances).
 */
final class ClearanceReview
{
    public const string CASE_SUSPENDED = 'clearance_suspended';

    public const string CASE_DUE = 'clearance_review_due';

    public function __construct(
        private readonly ScreeningClearances $clearances,
        private readonly ListEntryFingerprints $fingerprints,
        private readonly SepaExceptionQueue $exceptions,
        private readonly CustomerScreening $customers,
    ) {
    }

    /**
     * @return array{fingerprinted: int, suspended: int, due: int}
     */
    public function run(): array
    {
        $counts = ['fingerprinted' => 0, 'suspended' => 0, 'due' => 0];
        $noticeDays = max(0, (int) config('sepa.screening.clearance_review_notice_days', 30));

        SepaScreeningClearance::query()
            ->whereNull('revoked_at')
            ->whereNull('suspended_at')
            ->chunkById(200, function ($clearances) use (&$counts, $noticeDays): void {
                foreach ($clearances as $clearance) {
                    $now = $this->fingerprints->for($clearance->entity_key);
                    // An entry that is not on the list now cannot hit, so it
                    // needs no review. If it comes back changed, its
                    // fingerprint differs and the clearance is suspended then.
                    if ($now === null) {
                        continue;
                    }

                    if ($clearance->entity_fingerprint === null) {
                        $this->clearances->recordFingerprint($clearance);
                        $counts['fingerprinted']++;
                    } elseif ($now !== $clearance->entity_fingerprint) {
                        $counts['suspended'] += $this->suspend($clearance, ScreeningClearances::SUSPENDED_ENTRY_CHANGED, $now, sprintf(
                            'The list entry %s changed after this clearance was made. A name, an alias, a birth date or an amendment of the entry is new. The clearance is suspended, so the match hits again. Compare %s with the entry as it stands now. If it is still another person, ask to renew the clearance. Otherwise revoke it.',
                            $clearance->entity_key,
                            $clearance->subject_name,
                        ));

                        continue;
                    }

                    $due = $clearance->review_due_at;
                    if ($due === null) {
                        continue;
                    }
                    if ($due->lte(now())) {
                        $counts['suspended'] += $this->suspend($clearance, ScreeningClearances::SUSPENDED_YEARLY_REVIEW, $due->toDateString(), sprintf(
                            'This clearance was not reviewed for a year, so it is suspended and the match hits again. Compare %s with the list entry %s as it stands now. If it is still another person, ask to renew the clearance. Otherwise revoke it.',
                            $clearance->subject_name,
                            $clearance->entity_key,
                        ));
                    } elseif ($due->lte(now()->addDays($noticeDays))) {
                        $case = $this->exceptions->openOnceFor(self::CASE_DUE, 'review_key', $clearance->id . ':due:' . $due->toDateString(), self::details($clearance) + [
                            'note' => sprintf(
                                'This clearance is due for its yearly review on %s. Compare %s with the list entry %s as it stands now. If it is still another person, ask to renew the clearance before that date. Otherwise revoke it. If nobody renews it, it is suspended on that date.',
                                $due->toDateString(),
                                $clearance->subject_name,
                                $clearance->entity_key,
                            ),
                        ]);
                        $counts['due'] += $case->wasRecentlyCreated ? 1 : 0;
                    }
                }
            });

        return $counts;
    }

    /**
     * Renew a clearance after review (with the second approval), and end
     * the cases about it.
     */
    public function renew(SepaScreeningClearance $clearance, User $operator, string $note, ?SepaApproval $approval = null): void
    {
        $this->clearances->renew($clearance, $operator, $note, $approval);

        SepaExceptionQueue::audit($operator, 'sepa.clearance_renewed', null, [
            'clearance_id' => $clearance->id,
            'entity_key'   => $clearance->entity_key,
            'user_id'      => $clearance->user_id,
            'approval'     => $approval?->uuid,
            'note'         => $note,
        ]);

        $this->exceptions->resolveAll(
            SepaException::query()
                ->whereIn('type', [self::CASE_SUSPENDED, self::CASE_DUE])
                ->where('status', SepaException::OPEN)
                ->whereNull('sepa_payment_id')
                ->get()
                ->filter(fn (SepaException $case): bool => (int) ($case->details['clearance_id'] ?? 0) === $clearance->id),
            $operator,
            'The clearance was renewed. ' . $note,
        );

        // The hit that the suspension brought back is decided by the
        // renewal only when it is the same name of the same customer on the
        // same list entry. An open hit case keeps a hit even after a clean
        // check, so that case is closed, with the evidence record that a
        // decision on the case writes too. A hit case about another name
        // stays open for its own decision.
        if ($clearance->kind === ScreeningClearances::CUSTOMER && $clearance->user_id !== null) {
            $row = SepaCustomerScreening::query()->where('user_id', $clearance->user_id)->first();
            $customer = User::query()->find($clearance->user_id);
            $sameHit = $row instanceof SepaCustomerScreening && $customer instanceof User && $row->confirmed_at === null && $row->case_uuid !== null
                && $row->entity_key === $clearance->entity_key && $row->subject_key === $clearance->subject_key;
            if ($sameHit) {
                $case = SepaException::query()->where('uuid', $row->case_uuid)->where('status', SepaException::OPEN)->first();
                if ($case instanceof SepaException && $this->exceptions->resolve($case, $operator, 'The clearance for this list entry was renewed after review. ' . $note)) {
                    SepaCustomerScreeningEvent::record($customer, 'cleared', [
                        'entity_key'   => $row->entity_key,
                        'matched_name' => $row->matched_name,
                        'list_name'    => $row->list_name,
                        'list_ref'     => $row->list_ref,
                        'operator_id'  => $operator->id,
                        'note'         => 'The clearance was renewed after review. ' . $note,
                    ]);
                }
            }
        }

        $this->screenCustomer($clearance);
    }

    private function suspend(SepaScreeningClearance $clearance, string $reason, string $stamp, string $note): int
    {
        if (! $this->clearances->suspend($clearance, $reason)) {
            return 0;
        }

        $this->exceptions->openOnceFor(self::CASE_SUSPENDED, 'review_key', $clearance->id . ':' . $reason . ':' . $stamp, self::details($clearance) + [
            'reason' => $reason,
            'note'   => $note,
        ]);
        Log::warning('SEPA: a sanctions clearance was suspended for review.', ['clearance_id' => $clearance->id, 'reason' => $reason]);

        $this->screenCustomer($clearance);

        return 1;
    }

    private function screenCustomer(SepaScreeningClearance $clearance): void
    {
        if ($clearance->kind !== ScreeningClearances::CUSTOMER || $clearance->user_id === null) {
            return;
        }

        $customer = User::query()->find($clearance->user_id);
        if ($customer instanceof User) {
            $this->customers->screen($customer);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function details(SepaScreeningClearance $clearance): array
    {
        return [
            'clearance_id' => $clearance->id,
            'kind'         => $clearance->kind,
            'subject_name' => $clearance->subject_name,
            'entity_key'   => $clearance->entity_key,
            'matched_name' => $clearance->matched_name,
            'user_id'      => $clearance->user_id,
        ];
    }
}

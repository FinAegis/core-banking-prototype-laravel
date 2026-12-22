<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Finventi\Rails\FinventiDirectDebitCollections;
use App\Domain\Sepa\Finventi\Rails\FinventiReceivedCredits;
use App\Domain\Sepa\Finventi\Rails\FinventiSwiftPayments;
use App\Domain\Sepa\Models\SepaApproval;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SepaScreeningClearance;
use App\Domain\Sepa\Screening\ListEntryFingerprints;
use App\Domain\Sepa\Screening\ScreeningClearances;
use App\Domain\User\Models\UserInvitation;
use App\Infrastructure\Database\Savepoint;
use App\Models\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Throwable;

/**
 * A second approval for the SEPA decisions that release money (legal review
 * of 2026-12-18, point M8): releasing frozen incoming money, sending a held
 * outgoing payment and clearing a customer hit. Clearing a payee or a
 * customer stores a clearance, so creating a clearance is covered too.
 *
 * One administrator requests the decision (in the admin panel or on the
 * command line). Another administrator who also holds the compliance officer
 * role approves it in the admin panel, and only then it runs, with the
 * approver as the operator. The services refuse these decisions without an
 * approval that is running (assertApproved), so no entry point acts alone.
 */
final class SepaApprovals
{
    public const string RELEASE_FROZEN = 'release_frozen';

    public const string SEND_HELD = 'send_held';

    public const string CLEAR_CUSTOMER_HIT = 'clear_customer_hit';

    public const string RENEW_CLEARANCE = 'renew_clearance';

    public const string VIA_PANEL = 'panel';

    public const string VIA_CONSOLE = 'console';

    public const string APPROVER_ROLE = 'compliance_officer';

    /** @var array<string, string> */
    public const array LABELS = [
        self::RELEASE_FROZEN     => 'Release frozen money',
        self::SEND_HELD          => 'Send a held payment',
        self::CLEAR_CUSTOMER_HIT => 'Clear a customer hit',
        self::RENEW_CLEARANCE    => 'Renew a clearance',
    ];

    public const string PENDING_TEXT = 'Another administrator with the compliance officer role approves it in the admin panel, under SEPA approvals.';

    public const string CONSOLE_TEXT = 'Confirm the request yourself in the admin panel, under SEPA approvals. Then another administrator with the compliance officer role approves it there.';

    /** A running approval older than this may be closed as unfinished. */
    public const int UNFINISHED_AFTER_MINUTES = 15;

    public function __construct(
        private readonly Container $container,
    ) {
    }

    public static function required(): bool
    {
        return (bool) config('sepa.four_eyes_required', true);
    }

    /**
     * The approval a decision on a payment needs, or null when one
     * administrator may take it alone.
     */
    public static function forDecision(SepaPayment $payment, string $outcome): ?string
    {
        return match (true) {
            $outcome === 'credited' && $payment->status === SepaPaymentStatus::Frozen => self::RELEASE_FROZEN,
            $outcome === 'sent' && $payment->status === SepaPaymentStatus::Held       => self::SEND_HELD,
            default                                                                   => null,
        };
    }

    public static function canApprove(User $user): bool
    {
        return $user->hasRole('admin') && $user->hasRole(self::APPROVER_ROLE);
    }

    /**
     * The guard inside the services: while the second approval is required,
     * the decision runs only from an approval that is running now for this
     * action and this subject.
     */
    public static function assertApproved(?SepaApproval $approval, string $action, SepaPayment|User|SepaScreeningClearance $subject): void
    {
        if (! self::required()) {
            return;
        }

        $running = $approval instanceof SepaApproval
            && $approval->status === SepaApproval::EXECUTING
            && $approval->action === $action
            && $approval->subject_key === self::subjectKey($subject);
        if (! $running) {
            throw new SepaOperatorRefused('This decision needs a second approval. Request it, and ' . lcfirst(self::PENDING_TEXT));
        }
    }

    /**
     * Ask for a decision. The same open request is returned when it exists.
     * Releasing money whose freeze was confirmed also needs the number of the
     * authority's authorisation, which the approver then sees.
     */
    public function request(string $action, SepaPayment|User|SepaScreeningClearance $subject, string $note, User $requester, string $via, ?string $authorisation = null): SepaApproval
    {
        SepaExceptionQueue::assertAdmin($requester);
        $note = self::note($note);
        if (! in_array($via, [self::VIA_PANEL, self::VIA_CONSOLE], true)) {
            throw new SepaOperatorRefused('A request must come from the admin panel or the command line.');
        }
        // A renewal approves one version of the list entry. Without the
        // entry on the list there is no version to approve.
        if ($action === self::RENEW_CLEARANCE && $subject instanceof SepaScreeningClearance && (new ListEntryFingerprints())->for($subject->entity_key) === null) {
            throw new SepaOperatorRefused(ScreeningClearances::OFF_THE_LIST);
        }
        if (! self::fits($action, $subject)) {
            throw new SepaOperatorRefused('This decision does not fit the ' . match (true) {
                $subject instanceof User                   => 'customer',
                $subject instanceof SepaScreeningClearance => 'clearance',
                default                                    => 'payment',
            } . ' in its current state.');
        }

        $context = self::context($action, $subject);
        if ($action === self::RELEASE_FROZEN && $subject instanceof SepaPayment && isset($subject->metadata['freeze_decision'])) {
            $context = ['authorisation' => SepaFreezeDecisions::authorisationNumber($authorisation)];
        }

        $open = $this->open($action, $subject);
        if ($open instanceof SepaApproval) {
            return self::reused($open, $context);
        }

        try {
            $approval = Savepoint::forModel(SepaApproval::class, fn () => SepaApproval::query()->create([
                'uuid'             => (string) Str::uuid(),
                'action'           => $action,
                'sepa_payment_id'  => $subject instanceof SepaPayment ? $subject->id : null,
                'customer_user_id' => $subject instanceof User ? $subject->id : null,
                'clearance_id'     => $subject instanceof SepaScreeningClearance ? $subject->id : null,
                'subject_key'      => self::subjectKey($subject),
                'note'             => $note,
                'context'          => $context,
                'requested_by'     => $requester->id,
                'requested_via'    => $via,
                'confirmed_at'     => $via === self::VIA_PANEL ? now() : null,
                'status'           => SepaApproval::PENDING,
                'pending_marker'   => true,
            ]));
        } catch (UniqueConstraintViolationException) {
            // Another request for the same decision was made at this moment.
            $open = $this->open($action, $subject);
            if (! $open instanceof SepaApproval) {
                throw new SepaOperatorRefused('The request could not be stored. Try again.');
            }

            return self::reused($open, $context);
        }

        $this->audit($requester, 'sepa.approval_requested', $approval);

        return $approval;
    }

    /**
     * Approve a request: the decision runs now, with the approver as the
     * operator. A refusal by the service is kept on the request and thrown.
     */
    public function approve(SepaApproval $approval, User $approver, string $note): void
    {
        SepaExceptionQueue::assertAdmin($approver);
        if ($approver->id === $approval->requested_by) {
            throw new SepaOperatorRefused('The request must be approved by another administrator, not by the one who made it.');
        }
        if (! self::canApprove($approver)) {
            throw new SepaOperatorRefused('Only an administrator with the compliance officer role can approve this decision.');
        }
        if (self::invitedEachOther($approver, $approval->requested_by)) {
            throw new SepaOperatorRefused('The request must be approved by someone who did not invite the administrator who asked, and was not invited by them.');
        }
        if ($approval->confirmed_at === null) {
            throw new SepaOperatorRefused('The administrator who asked on the command line must first confirm the request in the admin panel, under SEPA approvals.');
        }
        $note = self::note($note);

        $claimed = SepaApproval::query()
            ->whereKey($approval->id)
            ->where('status', SepaApproval::PENDING)
            ->update([
                'status'        => SepaApproval::EXECUTING,
                'decided_by'    => $approver->id,
                'decision_note' => $note,
                'decided_at'    => now(),
            ]);
        if ($claimed !== 1) {
            throw new SepaOperatorRefused('This request was already decided.');
        }
        $approval->refresh();

        try {
            $done = $this->execute($approval, $approver);
            if (! $done || ! $this->took($approval, $approver)) {
                throw new SepaOperatorRefused('The decision did not change the payment. Another operator may have decided it first. Look at it again.');
            }
        } catch (Throwable $e) {
            $message = $e instanceof SepaOperatorRefused || $e instanceof SepaPaymentRefused
                ? $e->getMessage()
                : 'An unexpected error stopped the decision (' . $e::class . '). Look at the payment again before you ask again.';
            $approval->forceFill(['status' => SepaApproval::FAILED, 'pending_marker' => null, 'error' => mb_substr($message, 0, 2000)])->save();
            $this->audit($approver, 'sepa.approval_failed', $approval, ['error' => $message]);

            throw $e;
        }

        $approval->forceFill(['status' => SepaApproval::APPROVED, 'pending_marker' => null])->save();
        $this->audit($approver, 'sepa.approval_approved', $approval);
    }

    /**
     * Refuse a request, or withdraw one's own. Nothing moves.
     */
    public function reject(SepaApproval $approval, User $operator, string $note): void
    {
        SepaExceptionQueue::assertAdmin($operator);
        if ($operator->id !== $approval->requested_by && ! self::canApprove($operator)) {
            throw new SepaOperatorRefused('Only the administrator who made the request, or one with the compliance officer role, can refuse it.');
        }
        $note = self::note($note);

        $rejected = SepaApproval::query()
            ->whereKey($approval->id)
            ->where('status', SepaApproval::PENDING)
            ->update([
                'status'         => SepaApproval::REJECTED,
                'pending_marker' => null,
                'decided_by'     => $operator->id,
                'decision_note'  => $note,
                'decided_at'     => now(),
            ]);
        if ($rejected !== 1) {
            throw new SepaOperatorRefused('This request was already decided.');
        }

        $this->audit($operator, 'sepa.approval_rejected', $approval->refresh());
    }

    /**
     * The administrator who asked on the command line confirms the request
     * in the signed-in admin panel, so the record names a real requester.
     */
    public function confirm(SepaApproval $approval, User $requester): void
    {
        SepaExceptionQueue::assertAdmin($requester);
        if ($requester->id !== $approval->requested_by) {
            throw new SepaOperatorRefused('Only the administrator who asked can confirm the request.');
        }

        $confirmed = SepaApproval::query()
            ->whereKey($approval->id)
            ->where('status', SepaApproval::PENDING)
            ->whereNull('confirmed_at')
            ->update(['confirmed_at' => now()]);
        if ($confirmed !== 1) {
            throw new SepaOperatorRefused('This request is already confirmed or decided.');
        }

        $this->audit($requester, 'sepa.approval_confirmed', $approval->refresh());
    }

    /**
     * Close an approval that stopped halfway (the worker died while the
     * decision ran). An operator checks the payment or the customer first;
     * the decision may be asked for again afterwards.
     */
    public function closeUnfinished(SepaApproval $approval, User $operator, string $note): void
    {
        SepaExceptionQueue::assertAdmin($operator);
        if (! self::canApprove($operator)) {
            throw new SepaOperatorRefused('Only an administrator with the compliance officer role can close an unfinished approval.');
        }
        $note = self::note($note);

        $closed = SepaApproval::query()
            ->whereKey($approval->id)
            ->where('status', SepaApproval::EXECUTING)
            ->where('updated_at', '<=', now()->subMinutes(self::UNFINISHED_AFTER_MINUTES))
            ->update([
                'status'         => SepaApproval::FAILED,
                'pending_marker' => null,
                'error'          => mb_substr('The approval stopped halfway and was closed by an operator. ' . $note, 0, 2000),
            ]);
        if ($closed !== 1) {
            throw new SepaOperatorRefused(sprintf('Only an approval that has been running for more than %d minutes can be closed as unfinished.', self::UNFINISHED_AFTER_MINUTES));
        }

        $this->audit($operator, 'sepa.approval_closed_unfinished', $approval->refresh(), ['closed_by' => $operator->id, 'closing_note' => $note]);
    }

    public static function subjectKey(SepaPayment|User|SepaScreeningClearance $subject): string
    {
        return match (true) {
            $subject instanceof User                   => 'customer:',
            $subject instanceof SepaScreeningClearance => 'clearance:',
            default                                    => 'payment:',
        } . $subject->id;
    }

    private function execute(SepaApproval $approval, User $approver): bool
    {
        if ($approval->action === self::RENEW_CLEARANCE) {
            $clearance = SepaScreeningClearance::query()->find($approval->clearance_id);
            if (! $clearance instanceof SepaScreeningClearance) {
                throw new SepaOperatorRefused('The clearance of this request does not exist any more.');
            }
            $this->container->make(ClearanceReview::class)->renew($clearance, $approver, $approval->note, $approval);

            return true;
        }

        if ($approval->action === self::CLEAR_CUSTOMER_HIT) {
            $customer = User::query()->find($approval->customer_user_id);
            if (! $customer instanceof User) {
                throw new SepaOperatorRefused('The customer of this request does not exist any more.');
            }
            // The hit must be the one the request was made for: the same
            // list entry, and not confirmed since.
            $now = self::context($approval->action, $customer) ?? [];
            $then = $approval->context ?? [];
            $same = ($now['entity_key'] ?? null) === ($then['entity_key'] ?? null)
                && ($now['matched_name'] ?? null) === ($then['matched_name'] ?? null)
                && ($now['confirmed'] ?? null) === ($then['confirmed'] ?? null);
            if (! $same) {
                throw new SepaOperatorRefused('The customer\'s hit has changed since the request, to another list entry or to a confirmed hit. Look at it again and ask again if it is still a namesake.');
            }
            $this->container->make(CustomerScreening::class)->decide($customer, 'cleared', $approver, $approval->note, $approval);

            return true;
        }

        $payment = SepaPayment::query()->find($approval->sepa_payment_id);
        if (! $payment instanceof SepaPayment) {
            throw new SepaOperatorRefused('The payment of this request does not exist any more.');
        }

        if ($approval->action === self::SEND_HELD) {
            if ($payment->scheme === SepaScheme::Swift) {
                $this->container->make(FinventiSwiftPayments::class)->decideHeld($payment, 'sent', $approver, $approval->note, $approval);

                return true;
            }

            return $this->container->make(SepaOperatorActions::class)->decide($payment, 'sent', $approver, $approval->note, $approval);
        }

        if (FinventiDirectDebitCollections::isCollection($payment)) {
            $this->container->make(FinventiDirectDebitCollections::class)->release($payment, $approver, $approval->note, $approval);

            return true;
        }
        if (FinventiReceivedCredits::isReceived($payment)) {
            $this->container->make(FinventiReceivedCredits::class)->release($payment, $approver, $approval->note, $approval);

            return true;
        }

        return $this->container->make(SepaOperatorActions::class)->decide($payment, 'credited', $approver, $approval->note, $approval);
    }

    /**
     * Whether the decision changed what it was meant to change. A service
     * that lost a race to another operator may return without an error.
     */
    private function took(SepaApproval $approval, User $approver): bool
    {
        if (in_array($approval->action, [self::CLEAR_CUSTOMER_HIT, self::RENEW_CLEARANCE], true)) {
            return true;
        }

        $payment = SepaPayment::query()->find($approval->sepa_payment_id);
        if (! $payment instanceof SepaPayment) {
            return false;
        }
        if ($approval->action === self::SEND_HELD) {
            // Refusing a held payment rejects it with LEGL.
            return $payment->status !== SepaPaymentStatus::Held
                && ! ($payment->status === SepaPaymentStatus::Rejected && $payment->reason_code === 'LEGL');
        }
        if (FinventiDirectDebitCollections::isCollection($payment)) {
            $hold = $payment->metadata['credit_hold'] ?? null;

            return is_array($hold) && ($hold['released_by'] ?? null) === $approver->id;
        }

        return $payment->status === SepaPaymentStatus::Credited;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function context(string $action, SepaPayment|User|SepaScreeningClearance $subject): ?array
    {
        // A renewal approves the version of the entry the operator reviewed.
        if ($action === self::RENEW_CLEARANCE && $subject instanceof SepaScreeningClearance) {
            return [
                'fingerprint'       => (new ListEntryFingerprints())->for($subject->entity_key),
                'suspension_reason' => $subject->suspension_reason,
            ];
        }
        if ($action !== self::CLEAR_CUSTOMER_HIT || ! $subject instanceof User) {
            return null;
        }
        $row = SepaCustomerScreening::query()->where('user_id', $subject->id)->first();

        return [
            'entity_key'   => $row?->entity_key,
            'matched_name' => $row?->matched_name,
            'confirmed'    => $row?->confirmed_at !== null,
        ];
    }

    private static function invitedEachOther(User $approver, int $requesterId): bool
    {
        $requester = User::query()->find($requesterId);
        if (! $requester instanceof User) {
            return false;
        }

        return UserInvitation::query()
            ->where(function ($query) use ($approver, $requester): void {
                $query->where(fn ($q) => $q->where('invited_by', $approver->id)->whereRaw('LOWER(email) = ?', [mb_strtolower($requester->email)]))
                    ->orWhere(fn ($q) => $q->where('invited_by', $requester->id)->whereRaw('LOWER(email) = ?', [mb_strtolower($approver->email)]));
            })
            ->exists();
    }

    private static function fits(string $action, SepaPayment|User|SepaScreeningClearance $subject): bool
    {
        if ($action === self::RENEW_CLEARANCE || $subject instanceof SepaScreeningClearance) {
            return $action === self::RENEW_CLEARANCE && $subject instanceof SepaScreeningClearance && $subject->revoked_at === null;
        }
        if ($action === self::CLEAR_CUSTOMER_HIT) {
            if (! $subject instanceof User) {
                return false;
            }
            $row = SepaCustomerScreening::query()->where('user_id', $subject->id)->first();

            return $row instanceof SepaCustomerScreening && ($row->status === SepaCustomerScreening::HIT || $row->confirmed_at !== null);
        }

        if (! $subject instanceof SepaPayment) {
            return false;
        }

        // The same routing as execute(): each kind of payment has its own
        // service and its own state in which it can be released or sent.
        if (FinventiDirectDebitCollections::isCollection($subject)) {
            $hold = $subject->metadata['credit_hold'] ?? null;

            return $action === self::RELEASE_FROZEN && $subject->status === SepaPaymentStatus::Settled
                && is_array($hold) && ($hold['released_by'] ?? null) === null;
        }
        if (FinventiReceivedCredits::isReceived($subject)) {
            return $action === self::RELEASE_FROZEN && $subject->status === SepaPaymentStatus::Frozen;
        }
        if ($subject->scheme === SepaScheme::Swift && $subject->direction === SepaDirection::Outgoing) {
            return $action === self::SEND_HELD && $subject->status === SepaPaymentStatus::Held;
        }

        $outcome = $action === self::RELEASE_FROZEN ? 'credited' : 'sent';

        return self::forDecision($subject, $outcome) === $action && in_array($outcome, SepaOperatorActions::outcomesFor($subject), true);
    }

    /**
     * An open request is reused only when it carries the same number of the
     * authority's authorisation, so the approver never records another one.
     *
     * @param array<string, mixed>|null $context
     */
    private static function reused(SepaApproval $open, ?array $context): SepaApproval
    {
        if (isset($context['authorisation']) && ($open->context['authorisation'] ?? null) !== $context['authorisation']) {
            throw new SepaOperatorRefused('A release of this money already waits for its second approval, with another authorisation number or with none. Withdraw that request under SEPA approvals, then ask again.');
        }

        return $open;
    }

    private function open(string $action, SepaPayment|User|SepaScreeningClearance $subject): ?SepaApproval
    {
        return SepaApproval::query()
            ->where('action', $action)
            ->where('subject_key', self::subjectKey($subject))
            ->whereIn('status', [SepaApproval::PENDING, SepaApproval::EXECUTING])
            ->first();
    }

    private static function note(string $note): string
    {
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 2000) {
            throw new SepaOperatorRefused('A note of up to 2000 characters must say what was checked.');
        }

        return $note;
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function audit(User $operator, string $event, SepaApproval $approval, array $extra = []): void
    {
        SepaExceptionQueue::audit($operator, $event, $approval->sepa_payment_id !== null ? SepaPayment::query()->find($approval->sepa_payment_id) : null, [
            'approval'         => $approval->uuid,
            'approval_action'  => $approval->action,
            'customer_user_id' => $approval->customer_user_id,
            'clearance_id'     => $approval->clearance_id,
            'requested_by'     => $approval->requested_by,
            'requested_via'    => $approval->requested_via,
            'decided_by'       => $approval->decided_by,
            'note'             => $approval->note,
            'decision_note'    => $approval->decision_note,
        ] + $extra);
    }
}

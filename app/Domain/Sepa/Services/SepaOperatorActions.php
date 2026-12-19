<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Contracts\SepaTransport;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Exceptions\TransportException;
use App\Domain\Sepa\Finventi\Rails\FinventiRails;
use App\Domain\Sepa\Models\SepaApproval;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Screening\ScreeningClearances;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * What an operator may do to a payment after checking it with the payment
 * system: decide a payment that is stuck or unknown, and send a stored
 * answer again. Only an admin may, every decision needs a note, and each
 * one writes an audit row.
 */
final class SepaOperatorActions
{
    /** Cases that a decision answers. */
    private const array DECIDED_CASES = ['stuck_pending', 'unknown_overdue', 'answer_not_sent', 'statement_missing'];

    /** The shortest time a resend holds its case. */
    private const int RESEND_LOCK_MIN_SECONDS = 180;

    public function __construct(
        private readonly SepaPaymentService $payments,
        private readonly SepaExceptionQueue $exceptions,
        private readonly LedgerPostingService $ledger,
        private readonly SepaTransport $transport,
        private readonly ScreeningClearances $clearances,
        private readonly CustomerScreening $customers,
    ) {
    }

    /**
     * The outcomes an operator may choose for this payment now.
     *
     * @return list<string>
     */
    public static function outcomesFor(SepaPayment $payment): array
    {
        $outcomes = self::outcomesByStatus($payment);

        // A pending, submitted or received payment may still be in the hands
        // of a worker (the debit booked, the message on its way). It is
        // offered only once it is old enough to count as stuck, or once a
        // case was opened for it. An unknown payment is always offered.
        if ($outcomes !== [] && ! in_array($payment->status, [SepaPaymentStatus::Unknown, SepaPaymentStatus::Frozen, SepaPaymentStatus::Held], true) && SepaInboundHandler::sanctionsHit($payment) === null) {
            $minutes = (int) config('sepa.exceptions.stuck_pending_minutes', 15);
            // Measured from the last change: a released held payment is pending
            // again from that moment, however old it is.
            $stuck = $payment->updated_at !== null && $payment->updated_at->lte(now()->subMinutes($minutes));
            $hasCase = SepaException::query()
                ->where('sepa_payment_id', $payment->id)
                ->where('status', SepaException::OPEN)
                ->exists();
            if (! $stuck && ! $hasCase) {
                return [];
            }
        }

        return $outcomes;
    }

    /**
     * @return list<string>
     */
    private static function outcomesByStatus(SepaPayment $payment): array
    {
        return match (true) {
            // Direct debits, SWIFT and T2 have their own operator actions
            // (FinventiRailActions), with their own currency and bookings.
            FinventiRails::isRail($payment->scheme) => [],
            // A payment held after a sanctions hit: sent once the operator
            // finds the match false, or refused (the money comes back).
            $payment->direction === SepaDirection::Outgoing && $payment->status === SepaPaymentStatus::Held => ['sent', 'rejected'],
            $payment->direction === SepaDirection::Outgoing
                && in_array($payment->status, [SepaPaymentStatus::Pending, SepaPaymentStatus::Submitted, SepaPaymentStatus::Unknown], true) => ['settled', 'rejected'],
            // A sanctions hit whose answer may have reached the system is
            // frozen once the money is seen, never credited.
            $payment->direction === SepaDirection::Incoming && $payment->status === SepaPaymentStatus::Received => SepaInboundHandler::sanctionsHit($payment) !== null ? ['frozen', 'rejected'] : ['credited', 'rejected'],
            // Frozen money is only ever released, never sent back. Without a
            // euro account to take it, it stays frozen until the authority
            // decides; there is nothing to choose here.
            $payment->direction === SepaDirection::Incoming && $payment->status === SepaPaymentStatus::Frozen => self::creditable($payment) ? ['credited'] : [],
            default                                                                                           => [],
        };
    }

    private static function creditable(SepaPayment $payment): bool
    {
        return $payment->account_uuid !== null && $payment->currency === 'EUR' && $payment->amount_cents > 0;
    }

    /**
     * Decide a payment. Returns false when another worker moved it first.
     */
    public function decide(SepaPayment $payment, string $outcome, User $operator, string $note, ?SepaApproval $approval = null, ?string $authorisation = null): bool
    {
        SepaExceptionQueue::assertAdmin($operator);

        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 2000) {
            throw new SepaOperatorRefused('A note of up to 2000 characters must say what was checked.');
        }

        $payment->refresh();
        if (! in_array($outcome, self::outcomesFor($payment), true)) {
            if (in_array($outcome, self::outcomesByStatus($payment), true)) {
                throw new SepaOperatorRefused(sprintf(
                    'This payment may still be on its way. Decide it after %d minutes, or once a case is open for it.',
                    (int) config('sepa.exceptions.stuck_pending_minutes', 15),
                ));
            }

            throw new SepaOperatorRefused('This payment cannot be decided in its current state.');
        }

        // Releasing frozen money and sending a held payment need a second
        // approval (legal review of 2026-12-18, point M8).
        $needs = SepaApprovals::forDecision($payment, $outcome);
        if ($needs !== null) {
            SepaApprovals::assertApproved($approval, $needs, $payment);
        }
        // Money whose freeze was confirmed is released only with the
        // authority's authorisation (legal review point M4).
        $authorisation = $outcome === 'credited' && $payment->status === SepaPaymentStatus::Frozen
            ? SepaFreezeDecisions::releaseAuthorisation($payment, $approval, $authorisation)
            : null;

        // Releasing frozen money, and deciding a held payment, is the
        // compliance decision on the hit.
        $released = in_array($payment->status, [SepaPaymentStatus::Frozen, SepaPaymentStatus::Held], true);

        $moved = match (true) {
            $payment->status === SepaPaymentStatus::Held    => $this->decideHeld($payment, $outcome, $operator, $note),
            $payment->direction === SepaDirection::Outgoing => $this->decideOutgoing($payment, $outcome),
            default                                         => $this->decideIncoming($payment, $outcome),
        };

        if (! $moved) {
            return false;
        }
        if ($authorisation !== null) {
            SepaFreezeDecisions::recordRelease($payment, $authorisation, $operator);
        }

        SepaExceptionQueue::audit($operator, 'sepa.payment_decided', $payment, [
            'outcome' => $outcome,
            'note'    => $note,
            'status'  => $payment->refresh()->status->value,
        ] + ($authorisation !== null ? ['authorisation' => $authorisation] : []));

        $this->exceptions->resolveAll(
            SepaException::query()
                ->where('sepa_payment_id', $payment->id)
                ->whereIn('type', $released ? [...self::DECIDED_CASES, 'screening_hit'] : self::DECIDED_CASES)
                ->where('status', SepaException::OPEN)
                ->get(),
            $operator,
            $note,
        );

        return true;
    }

    /**
     * Send the stored answer of an answer_not_sent case again. Returns false
     * when it could not be sent; the error is added to the case note.
     *
     * One send per case runs at a time, so a double click sends the answer
     * once: the second is refused while the first runs, and after it the
     * case is closed.
     */
    public function resendAnswer(SepaException $case, User $operator): bool
    {
        SepaExceptionQueue::assertAdmin($operator);

        $lock = Cache::lock(self::resendLockKey($case), self::resendLockSeconds());
        if (! $lock->get()) {
            throw new SepaOperatorRefused('This answer is being sent right now. Look at the case again in a moment.');
        }

        try {
            return $this->resendLocked($case, $operator);
        } finally {
            $lock->release();
        }
    }

    /**
     * How long a resend holds its case. The transport call runs inside the
     * lock, so it must outlast the slowest send: a Finventi answer can take
     * a token and a call, both again after a 401, and a read before the
     * write, each up to the configured timeout. At least three minutes.
     */
    public static function resendLockSeconds(): int
    {
        return max(self::RESEND_LOCK_MIN_SECONDS, 8 * max(1, (int) config('sepa.finventi.timeout_seconds', 20)));
    }

    /**
     * The name of the lock held while a case's answer is sent again.
     */
    public static function resendLockKey(SepaException $case): string
    {
        return "sepa:resend-answer:{$case->uuid}";
    }

    private function resendLocked(SepaException $case, User $operator): bool
    {
        $case->refresh();
        $payment = $case->payment;
        $xml = $case->details['xml'] ?? null;
        if ($case->type !== 'answer_not_sent' || $case->status !== SepaException::OPEN || ! $payment instanceof SepaPayment || ! is_string($xml)) {
            throw new SepaOperatorRefused('Only an open case of an answer that was not sent can be sent again.');
        }

        if ($payment->scheme === SepaScheme::SctInst) {
            throw new SepaOperatorRefused('An instant payment cannot be answered late. Decide the payment instead.');
        }

        try {
            $this->transport->submit($xml, $payment->scheme);
        } catch (TransportException $e) {
            $this->addNote($case, 'Sending the answer again failed: ' . mb_substr($e->getMessage(), 0, 300));

            return false;
        } catch (Throwable $e) {
            // Not a known transport answer: the message may or may not have
            // left, so the operator checks before sending it again.
            report($e);
            $this->addNote($case, 'Sending the answer again failed with an unexpected error. It is not known whether it was sent. Check with the payment system before sending it again.');

            return false;
        }

        return $this->exceptions->resolve($case, $operator, 'The answer was sent again.');
    }

    private function addNote(SepaException $case, string $line): void
    {
        $before = trim((string) $case->note);
        $this->exceptions->note($case, ($before !== '' ? $before . "\n" : '') . $line);
    }

    private function decideHeld(SepaPayment $payment, string $outcome, User $operator, string $note): bool
    {
        if ($outcome === 'rejected') {
            if (! $payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => 'LEGL', 'rejected_at' => now()])) {
                return false;
            }
            $this->payments->ensureRefund($payment->refresh());

            return true;
        }

        if (! $this->payments->hasDebit($payment)) {
            throw new SepaOperatorRefused('This payment was never debited, so it cannot be sent. Reject it instead.');
        }

        // The payer may have been listed while the payment waited.
        $payer = $payment->user_id !== null ? User::query()->find($payment->user_id) : null;
        if (! $payer instanceof User || $this->customers->status($payer) !== CustomerScreening::CLEAR) {
            throw new SepaOperatorRefused('The payer is not cleared by the sanctions check now, so this payment cannot be sent. Keep it held, or reject it.');
        }

        if (! $this->payments->submitHeld($payment)) {
            return false;
        }

        // The match was false: clear this payee (IBAN and name) for the list
        // entry that hit, so the next payment to them is not held. Only a hit
        // on the payee's name is cleared; one in the purpose text is decided
        // payment by payment.
        $hit = $payment->metadata['screening_hit'] ?? null;
        $entityKey = is_array($hit) && is_string($hit['entity_key'] ?? null) && ($hit['via'] ?? 'name') === 'name' ? $hit['entity_key'] : null;
        if ($entityKey !== null) {
            $this->clearances->add(
                ScreeningClearances::COUNTERPARTY,
                ScreeningClearances::counterpartyKey($payment->creditor_iban, $payment->creditor_name),
                $payment->creditor_name,
                $entityKey,
                (string) ($hit['matched_name'] ?? ''),
                $note,
                $operator,
                null,
                is_string($hit['fingerprint'] ?? null) ? $hit['fingerprint'] : null,
            );
        }

        return true;
    }

    private function decideOutgoing(SepaPayment $payment, string $outcome): bool
    {
        if ($outcome === 'settled') {
            if (! $this->payments->hasDebit($payment)) {
                throw new SepaOperatorRefused('This payment was never debited, so it cannot be settled. Reject it instead.');
            }

            if ($payment->status === SepaPaymentStatus::Pending) {
                if (! $payment->moveTo(SepaPaymentStatus::Submitted, ['submitted_at' => now()])) {
                    return false;
                }
                $payment->refresh();
            }

            return $payment->moveTo(SepaPaymentStatus::Settled, ['settled_at' => now()]);
        }

        if (! $payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => 'OPER', 'rejected_at' => now()])) {
            return false;
        }

        $this->payments->ensureRefund($payment->refresh());

        return true;
    }

    private function decideIncoming(SepaPayment $payment, string $outcome): bool
    {
        if ($outcome === 'frozen') {
            return $payment->moveTo(SepaPaymentStatus::Frozen, ['settled_at' => now()]);
        }

        if ($outcome === 'rejected') {
            // A crash can leave a payment received after its credit was
            // booked. Rejecting it then would leave the customer the money.
            if ($this->ledger->find("sepa:in:{$payment->message_id}:{$payment->end_to_end_id}") !== null) {
                throw new SepaOperatorRefused('This payment was already credited. Credit it instead.');
            }

            return $payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => 'OPER', 'rejected_at' => now()]);
        }

        $account = $payment->account_uuid !== null
            ? Account::query()->withoutGlobalScopes()->where('uuid', $payment->account_uuid)->first()
            : null;
        if (! $account instanceof Account || $payment->currency !== 'EUR' || $payment->amount_cents <= 0) {
            throw new SepaOperatorRefused('This payment has no euro account to credit. Reject it instead.');
        }

        // Money is released only to a customer who is clear now (legal
        // review of 2026-12-18, point M1).
        $payee = User::query()->where('uuid', $account->user_uuid)->first();
        if (! $payee instanceof User || $this->customers->status($payee) !== CustomerScreening::CLEAR) {
            throw new SepaOperatorRefused('The payee is not cleared by the sanctions check now, so this payment cannot be credited. Keep it frozen.');
        }

        // The same reference as the automatic credit, so it books once.
        $this->ledger->post(new PostingRequest(
            reference: "sepa:in:{$payment->message_id}:{$payment->end_to_end_id}",
            kind: 'deposit',
            legs: [new PostingLeg($account->uuid, 'EUR', $payment->amount_cents, 'deposit', 'SEPA transfer from ' . mb_substr($payment->debtor_name, 0, 100))],
            metadata: ['sepa_payment' => $payment->uuid],
        ));

        return $payment->moveTo(SepaPaymentStatus::Credited, ['settled_at' => now()]);
    }
}

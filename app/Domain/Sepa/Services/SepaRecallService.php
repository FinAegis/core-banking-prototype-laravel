<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Account\Ledger\Exceptions\InsufficientFunds;
use App\Domain\Account\Ledger\Exceptions\PostingRefused;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\ISO20022\ValueObjects\Camt029;
use App\Domain\ISO20022\ValueObjects\Camt056;
use App\Domain\ISO20022\ValueObjects\Pacs004;
use App\Domain\Sepa\Aggregates\SepaPaymentAggregate;
use App\Domain\Sepa\Contracts\SepaTransport;
use App\Domain\Sepa\Contracts\TracksRecallRequests;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaRecallRefused;
use App\Domain\Sepa\Exceptions\TransportException;
use App\Domain\Sepa\Finventi\Rails\FinventiRails;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Models\User;
use DateTimeImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * SEPA recalls (camt.056) and their answers (camt.029, or the money back in
 * a pacs.004).
 *
 * We recall a payment we sent only on an operator's decision. A recall of a
 * payment we credited goes to the operator queue: the operator records the
 * payee's consent or refusal, and nothing moves on its own.
 */
final class SepaRecallService
{
    /** The longest an answer to a recall may hold its case; the transport calls run inside it. */
    private const int ANSWER_LOCK_SECONDS = 60;

    public const array REASONS = ['DUPL', 'TECH', 'FRAD', 'AC03', 'AM09', 'CUST'];

    /**
     * The reasons an operator may give when refusing a recall another bank
     * sent us, with what each means. This is the one list: the admin panel,
     * sepa:answer-recall and this service all read it. Every transport takes
     * these codes, and Finventi sends its own text with each one.
     */
    public const array REFUSAL_REASONS = [
        'CUST' => 'the customer does not agree',
        'NOAS' => 'the customer did not answer',
        'NOOR' => 'the original payment never reached us',
        'AC04' => 'the account is closed',
        'ARDT' => 'already returned',
        'LEGL' => 'a legal decision',
    ];

    public function __construct(
        private readonly SepaTransport $transport,
        private readonly LedgerPostingService $ledger,
        private readonly SepaExceptionQueue $exceptions,
    ) {
    }

    public function recallOutgoing(SepaPayment $payment, string $reasonCode, User $operator): void
    {
        SepaExceptionQueue::assertAdmin($operator);

        if (! in_array($reasonCode, self::REASONS, true)) {
            throw new SepaRecallRefused('A recall reason must be one of ' . implode(', ', self::REASONS) . '.');
        }

        if ($payment->direction !== SepaDirection::Outgoing || $payment->status !== SepaPaymentStatus::Settled) {
            throw new SepaRecallRefused('Only a settled payment that we sent can be recalled.');
        }

        // A direct debit is reversed and a SWIFT transfer has no SEPA recall;
        // both have their own operator actions (sepa:finventi-rail-action).
        if (FinventiRails::isRail($payment->scheme)) {
            throw new SepaRecallRefused('Only a SEPA credit transfer can be recalled. Use sepa:finventi-rail-action for a direct debit or a SWIFT transfer.');
        }

        $caseId = 'FAE-RCL-' . $payment->uuid;

        // Claim the recall under the row lock, so two operators cannot both
        // send one. The claim is taken back if the request is not sent.
        $claimed = DB::transaction(function () use ($payment, $caseId, $reasonCode, $operator): bool {
            $locked = SepaPayment::query()->whereKey($payment->id)->lockForUpdate()->first();
            if (! $locked instanceof SepaPayment || isset($locked->metadata['recall'])) {
                return false;
            }

            $locked->metadata = array_merge($locked->metadata ?? [], ['recall' => [
                'case_id'      => $caseId,
                'reason'       => $reasonCode,
                'operator_id'  => $operator->getKey(),
                'requested_at' => now()->toIso8601String(),
            ]]);
            $locked->save();

            return true;
        });

        if (! $claimed) {
            throw new SepaRecallRefused('This payment was already recalled.');
        }

        $request = new Camt056(
            messageId: 'FAEC' . bin2hex(random_bytes(15)),
            creationDateTime: new DateTimeImmutable(),
            caseId: $caseId,
            originalMessageId: $payment->message_id,
            originalMessageType: 'pacs.008.001.08',
            originalEndToEndId: $payment->end_to_end_id,
            originalUetr: $payment->uetr,
            amount: bcdiv((string) $payment->amount_cents, '100', 2),
            currency: $payment->currency,
            reasonCode: $reasonCode,
            reasonInfo: null,
        );

        try {
            $this->transport->submit($request->toXml(), $payment->scheme);
        } catch (TransportException $e) {
            if ($e->notSent()) {
                $payment->mergeMetadata(['recall' => null]);

                throw new SepaRecallRefused('The recall could not be sent, so it was not recorded. Try again later.');
            }

            // It may have reached the system, so it stays recorded.
            Log::warning('SEPA: it is not known whether a recall reached the system.', ['sepa_payment' => $payment->uuid, 'error' => $e->getMessage()]);
        }

        $payment->refresh();
        SepaPaymentAggregate::retrieve($payment->uuid)->recordRecallRequested($caseId, $reasonCode, (int) $operator->getKey())->persist();
        SepaExceptionQueue::audit($operator, 'sepa.recall_requested', $payment, ['case_id' => $caseId, 'reason' => $reasonCode]);
    }

    /**
     * The receiving bank answered our recall. A refusal is recorded and the
     * payment stays settled. An acceptance is only recorded: the money comes
     * with the pacs.004.
     */
    public function applyAnswer(Camt029 $answer): void
    {
        $payment = $this->payment(SepaDirection::Outgoing, $answer->originalMessageId, $answer->originalEndToEndId);
        $recall = $payment?->metadata['recall'] ?? null;

        if (! $payment instanceof SepaPayment || ! is_array($recall) || isset($recall['outcome'])) {
            return;
        }

        $outcome = $answer->status === 'CNCL' ? 'accepted' : 'refused';
        $payment->mergeMetadata(['recall' => array_merge($recall, [
            'outcome'       => $outcome,
            'answer_reason' => $answer->reasonCode,
            'answered_at'   => now()->toIso8601String(),
        ])]);

        SepaPaymentAggregate::retrieve($payment->uuid)->recordRecallAnswered($answer->caseId, $outcome, $answer->reasonCode, null)->persist();
    }

    /**
     * Another bank asks for a payment we received. A payment whose credit was
     * booked goes to the operator queue; a payment we never credited is
     * refused at once.
     */
    public function receive(Camt056 $request): void
    {
        $payment = $this->payment(SepaDirection::Incoming, $request->originalMessageId, $request->originalEndToEndId);

        if ($payment instanceof SepaPayment && $this->wasCredited($payment)) {
            $this->exceptions->open('recall_received', $payment, [
                'case_id'           => mb_substr($request->caseId, 0, 35),
                'recall_message_id' => mb_substr($request->messageId, 0, 35),
                'reason_code'       => mb_substr($request->reasonCode, 0, 4),
                'reason_info'       => $request->reasonInfo !== null ? mb_substr($request->reasonInfo, 0, 105) : null,
            ]);

            return;
        }

        $this->send((new Camt029(
            messageId: 'FAEA' . bin2hex(random_bytes(15)),
            creationDateTime: new DateTimeImmutable(),
            caseId: $request->caseId,
            originalMessageId: $request->originalMessageId,
            originalEndToEndId: $request->originalEndToEndId,
            status: 'RJCR',
            // Frozen money (a sanctions hit) is never sent back: legal reasons.
            // A payment already sent back is refused with ARDT; one we never
            // settled (rejected, or not credited) with NOOR, because the
            // original payment never reached the customer.
            reasonCode: match (true) {
                ! $payment instanceof SepaPayment => 'NOOR',
                $payment->status === SepaPaymentStatus::Frozen,
                SepaInboundHandler::sanctionsHit($payment) !== null => 'LEGL',
                $payment->status === SepaPaymentStatus::Returned    => 'ARDT',
                default                                             => 'NOOR',
            },
        ))->toXml(), $payment);
    }

    /**
     * The operator's decision on a recall we received. Accepting debits the
     * customer once and sends the money back; refusing answers with a
     * camt.029. Returns false when nothing was done: the case was already
     * resolved, or the money is no longer there (the case then stays open
     * with a note).
     *
     * One answer per case runs at a time: a second operator who answers the
     * same case meanwhile is refused, so the customer is never debited by
     * one while the other refuses.
     */
    public function answerIncoming(SepaException $case, bool $accept, ?string $reasonCode, User $operator): bool
    {
        SepaExceptionQueue::assertAdmin($operator);

        if (! $accept && $reasonCode !== null && ! array_key_exists($reasonCode, self::REFUSAL_REASONS)) {
            throw new SepaRecallRefused('A refusal reason must be one of ' . self::refusalReasonList() . '.');
        }

        $lock = Cache::lock(self::answerLockKey($case), self::ANSWER_LOCK_SECONDS);
        if (! $lock->get()) {
            throw new SepaRecallRefused('Another operator is answering this recall right now. Look at the case again in a moment.');
        }

        try {
            $case->refresh();

            return $this->answerLocked($case, $accept, $reasonCode, $operator);
        } finally {
            $lock->release();
        }
    }

    /**
     * The codes of the allowed refusal reasons.
     *
     * @return list<string>
     */
    public static function refusalReasonCodes(): array
    {
        return array_keys(self::REFUSAL_REASONS);
    }

    /**
     * The allowed refusal reasons as one line, for help and error texts.
     */
    public static function refusalReasonList(): string
    {
        $reasons = self::refusalReasonCodes();
        $last = array_pop($reasons);

        return implode(', ', $reasons) . ' or ' . $last;
    }

    /**
     * The name of the lock held while a recall case is answered.
     */
    public static function answerLockKey(SepaException $case): string
    {
        return "sepa:recall-answer:{$case->uuid}";
    }

    private function answerLocked(SepaException $case, bool $accept, ?string $reasonCode, User $operator): bool
    {
        $payment = $case->payment;
        if ($case->status !== SepaException::OPEN || $case->type !== 'recall_received' || ! $payment instanceof SepaPayment) {
            return false;
        }

        $caseId = (string) ($case->details['case_id'] ?? '');

        $returnReference = "sepa:in:{$payment->message_id}:{$payment->end_to_end_id}:return";
        $reversalReference = "{$returnReference}:reversal";
        $reversed = $this->ledger->find($reversalReference) !== null;

        if (! $accept) {
            // Once the money for the return was taken (and not given back),
            // only the acceptance may finish this case: a refusal would keep
            // money that belongs to nobody here.
            if ($this->ledger->find($returnReference) !== null && ! $reversed) {
                throw new SepaRecallRefused('The money for this return was already taken from the account. Accept the recall again to finish sending it back.');
            }

            $reason = $reasonCode ?? 'CUST';
            $this->send((new Camt029(
                messageId: $this->messageId('FAEA', $case),
                creationDateTime: new DateTimeImmutable(),
                caseId: $caseId,
                originalMessageId: $payment->message_id,
                originalEndToEndId: $payment->end_to_end_id,
                status: 'RJCR',
                reasonCode: $reason,
            ))->toXml(), $payment);

            return $this->close($case, $payment, $operator, 'refused', $reason, 'Recall refused.');
        }

        if ($payment->account_uuid === null) {
            return false;
        }

        if ($payment->status === SepaPaymentStatus::Frozen || SepaInboundHandler::sanctionsHit($payment) !== null) {
            $this->exceptions->note($case, 'This payment is frozen after a sanctions hit. Frozen money is not sent back without the authority\'s permission. Refuse the recall with reason LEGL.');

            return false;
        }

        if (! $this->wasCredited($payment)) {
            $this->exceptions->note($case, 'This payment was never credited, so there is nothing to send back. Refuse the recall.');

            return false;
        }

        // A debit that was given back because the recall had been closed is
        // final: taking the money again would never be sent anywhere.
        if ($reversed) {
            $this->exceptions->note($case, 'The money for this return was taken and given back, because the payment system had closed the recall. It cannot be accepted again here. Check the recall at the provider and resolve this case.');

            return false;
        }

        // The system may already have closed the recall, for example because
        // it was answered elsewhere. Its own record is read now, and the
        // money is not taken unless the recall still waits. A repeat after
        // the money was taken goes on, so that it is sent back.
        if ($this->transport instanceof TracksRecallRequests && $this->ledger->find($returnReference) === null) {
            $state = $this->transport->recallState($caseId);
            if ($state !== TracksRecallRequests::RECALL_OPEN) {
                $this->exceptions->note($case, $state === TracksRecallRequests::RECALL_UNKNOWN
                    ? 'The payment system could not tell whether this recall still waits for our answer. Nothing was taken from the account. Try again in a few minutes.'
                    : 'This recall no longer waits for our answer at the payment system; it was answered elsewhere or closed. Nothing was taken from the account. Check the recall at the provider and resolve this case.');

                return false;
            }
        }

        try {
            $this->ledger->post(new PostingRequest(
                reference: $returnReference,
                kind: 'withdrawal',
                legs: [new PostingLeg($payment->account_uuid, 'EUR', -$payment->amount_cents, 'withdrawal', 'SEPA transfer sent back after a recall')],
                metadata: ['sepa_payment' => $payment->uuid, 'sepa_case' => $case->uuid],
            ));
        } catch (InsufficientFunds) {
            $this->exceptions->note($case, 'There is not enough money in the account to return this payment.');

            return false;
        } catch (PostingRefused) {
            $this->exceptions->note($case, 'This account is frozen, so the payment cannot be returned now.');

            return false;
        }

        // A repeat after a crash books nothing more and sends the same message
        // id again, so the system can tell it is the same return.
        try {
            $this->sendReturn($payment, $case);
        } catch (TransportException $e) {
            if (! $e->notSent() || ! $this->transport instanceof TracksRecallRequests) {
                throw $e;
            }

            // The system refused our acceptance after the money was taken.
            // Its own record decides: the money went back after all, the
            // recall was closed (the money is given back to the customer), or
            // it still waits (the debit stays for another try).
            $state = $this->transport->recallState($caseId);
            if ($state === TracksRecallRequests::RECALL_CLOSED) {
                return $this->reverseReturn($case, $payment, $returnReference, $reversalReference);
            }
            if ($state !== TracksRecallRequests::RECALL_RETURNED) {
                $this->exceptions->note($case, 'The money for this return was taken, but the payment system did not take our acceptance: ' . mb_substr($e->getMessage(), 0, 200) . ' Accept the recall again to finish sending it back.');

                throw $e;
            }
        }

        // A payment whose credit was booked but whose row stayed received
        // (a crash between the two) is first brought up to date.
        if ($payment->status === SepaPaymentStatus::Received) {
            $payment->moveTo(SepaPaymentStatus::Credited, ['settled_at' => now()]);
        }
        if ($payment->status === SepaPaymentStatus::Credited) {
            $payment->moveTo(SepaPaymentStatus::Returned, ['reason_code' => 'FOCR']);
        }

        return $this->close($case, $payment, $operator, 'accepted', 'FOCR', 'Recall accepted; the payment was sent back.');
    }

    private function sendReturn(SepaPayment $payment, SepaException $case): void
    {
        $this->send((new Pacs004(
            messageId: $this->messageId('FAER', $case),
            creationDateTime: new DateTimeImmutable(),
            originalMessageId: $payment->message_id,
            originalMessageType: 'pacs.008.001.08',
            originalEndToEndId: $payment->end_to_end_id,
            returnedAmount: bcdiv((string) $payment->amount_cents, '100', 2),
            returnedCurrency: 'EUR',
            returnReasonCode: 'FOCR',
            returnReasonInfo: 'Returned after an accepted recall.',
        ))->toXml(), $payment);
    }

    /**
     * Give the customer back the money taken for a return that the payment
     * system will never make, because the recall was closed meanwhile. The
     * booking has its own stable reference, so it happens once. The case
     * stays open with a note for the operator.
     */
    private function reverseReturn(SepaException $case, SepaPayment $payment, string $returnReference, string $reversalReference): bool
    {
        if ($payment->account_uuid === null || $this->ledger->find($returnReference) === null) {
            return false;
        }

        try {
            $this->ledger->post(new PostingRequest(
                reference: $reversalReference,
                kind: 'deposit',
                legs: [new PostingLeg($payment->account_uuid, 'EUR', $payment->amount_cents, 'deposit', 'SEPA return cancelled: the recall was closed')],
                metadata: ['sepa_payment' => $payment->uuid, 'sepa_case' => $case->uuid],
            ));
        } catch (PostingRefused) {
            $this->exceptions->note($case, 'The payment system closed this recall after the money for the return was taken, and giving it back to the account was refused (the account may be frozen). Book it back by hand.');

            return false;
        }

        $this->exceptions->note($case, 'The payment system closed this recall after the money for the return was taken, so nothing was sent back. The money was given back to the account. Check the recall at the provider and resolve this case.');

        return false;
    }

    private function close(SepaException $case, SepaPayment $payment, User $operator, string $outcome, string $reason, string $note): bool
    {
        if (! $this->exceptions->resolveAnswered($case, $operator, $note)) {
            return false;
        }

        SepaPaymentAggregate::retrieve($payment->uuid)
            ->recordRecallAnswered((string) ($case->details['case_id'] ?? ''), $outcome, $reason, (int) $operator->getKey())
            ->persist();
        SepaExceptionQueue::audit($operator, 'sepa.recall_answered', $payment, ['case' => $case->uuid, 'outcome' => $outcome, 'reason' => $reason]);

        return true;
    }

    private function wasCredited(SepaPayment $payment): bool
    {
        return $payment->status === SepaPaymentStatus::Credited
            || ($payment->status === SepaPaymentStatus::Received
                && $this->ledger->find("sepa:in:{$payment->message_id}:{$payment->end_to_end_id}") !== null);
    }

    private function send(string $xml, ?SepaPayment $payment): void
    {
        try {
            $this->transport->submit($xml, $payment !== null ? $payment->scheme : SepaScheme::Sct);
        } catch (Throwable $e) {
            Log::error('SEPA: a recall message could not be sent.', ['sepa_payment' => $payment?->uuid, 'error' => $e->getMessage()]);

            throw $e;
        }
    }

    private function messageId(string $prefix, SepaException $case): string
    {
        return $prefix . substr(hash('sha256', $case->uuid), 0, 31);
    }

    private function payment(SepaDirection $direction, string $messageId, string $endToEndId): ?SepaPayment
    {
        return SepaPayment::query()
            ->where('direction', $direction->value)
            ->where('message_id', mb_substr($messageId, 0, 35))
            ->where('end_to_end_id', mb_substr($endToEndId, 0, 35))
            ->first();
    }
}

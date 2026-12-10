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
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaRecallRefused;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Models\User;
use DateTimeImmutable;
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
    private const array REASONS = ['DUPL', 'TECH', 'FRAD', 'AC03', 'AM09', 'CUST'];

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

        if (isset($payment->metadata['recall'])) {
            throw new SepaRecallRefused('This payment was already recalled.');
        }

        $caseId = 'FAE-RCL-' . $payment->uuid;
        $payment->mergeMetadata(['recall' => [
            'case_id'      => $caseId,
            'reason'       => $reasonCode,
            'operator_id'  => $operator->getKey(),
            'requested_at' => now()->toIso8601String(),
        ]]);

        SepaPaymentAggregate::retrieve($payment->uuid)->recordRecallRequested($caseId, $reasonCode, (int) $operator->getKey())->persist();
        SepaExceptionQueue::audit($operator, 'sepa.recall_requested', $payment, ['case_id' => $caseId, 'reason' => $reasonCode]);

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

        $this->transport->submit($request->toXml(), $payment->scheme);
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
     * Another bank asks for a payment we received. A credited payment goes
     * to the operator queue; a payment we never credited is refused at once.
     */
    public function receive(Camt056 $request): void
    {
        $payment = $this->payment(SepaDirection::Incoming, $request->originalMessageId, $request->originalEndToEndId);

        if ($payment instanceof SepaPayment && in_array($payment->status, [SepaPaymentStatus::Credited, SepaPaymentStatus::Received], true)) {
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
            reasonCode: $payment instanceof SepaPayment ? 'ARDT' : 'NOOR',
        ))->toXml(), $payment);
    }

    /**
     * The operator's decision on a recall we received. Accepting debits the
     * customer once and sends the money back; refusing answers with a
     * camt.029. Returns false when nothing was done: the case was already
     * resolved, or the money is no longer there (the case then stays open
     * with a note).
     */
    public function answerIncoming(SepaException $case, bool $accept, ?string $reasonCode, User $operator): bool
    {
        SepaExceptionQueue::assertAdmin($operator);

        $payment = $case->payment;
        if ($case->status !== SepaException::OPEN || $case->type !== 'recall_received' || ! $payment instanceof SepaPayment) {
            return false;
        }

        $caseId = (string) ($case->details['case_id'] ?? '');

        if (! $accept) {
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

        try {
            $this->ledger->post(new PostingRequest(
                reference: "sepa:in:{$payment->message_id}:{$payment->end_to_end_id}:return",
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

        if ($payment->status === SepaPaymentStatus::Credited) {
            $payment->moveTo(SepaPaymentStatus::Returned, ['reason_code' => 'FOCR']);
        }

        return $this->close($case, $payment, $operator, 'accepted', 'FOCR', 'Recall accepted; the payment was sent back.');
    }

    private function close(SepaException $case, SepaPayment $payment, User $operator, string $outcome, string $reason, string $note): bool
    {
        if (! $this->exceptions->resolve($case, $operator, $note)) {
            return false;
        }

        SepaPaymentAggregate::retrieve($payment->uuid)
            ->recordRecallAnswered((string) ($case->details['case_id'] ?? ''), $outcome, $reason, (int) $operator->getKey())
            ->persist();
        SepaExceptionQueue::audit($operator, 'sepa.recall_answered', $payment, ['case' => $case->uuid, 'outcome' => $outcome, 'reason' => $reason]);

        return true;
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

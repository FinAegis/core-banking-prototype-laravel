<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use App\Domain\ISO20022\Services\MessageParser;
use App\Domain\ISO20022\Services\MessageRegistry;
use App\Domain\ISO20022\ValueObjects\Camt029;
use App\Domain\ISO20022\ValueObjects\Camt056;
use App\Domain\ISO20022\ValueObjects\Pacs002;
use App\Domain\ISO20022\ValueObjects\Pacs004;
use App\Domain\ISO20022\ValueObjects\Pacs008;
use App\Domain\ISO20022\ValueObjects\Pacs028;
use App\Domain\Sepa\Contracts\SepaTransport;
use App\Domain\Sepa\Contracts\SettlesInstantLater;
use App\Domain\Sepa\Contracts\TracksRecallRequests;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\TransportException;
use App\Domain\Sepa\Models\SepaFinventiCancellation;
use App\Domain\Sepa\Models\SepaFinventiTransaction;
use App\Domain\Sepa\Models\SepaPayment;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reaches the SEPA schemes through the Inventi Payment Platform (Finventi)
 * instead of a direct CENTROlink connection. The payment flow keeps building
 * the same ISO 20022 messages; this transport turns each one into the
 * matching Finventi API call:
 *
 * - pacs.008 (a transfer we send) becomes POST /v3/payments/sepa;
 * - pacs.028 (a status inquiry for an instant payment without an answer)
 *   becomes a lookup of the payment at Finventi;
 * - pacs.002 (our answer to a payment we received) becomes the confirmation
 *   of a pending instant payment, or a return when we refuse a payment that
 *   has already settled;
 * - camt.056 (our recall of a payment we sent) becomes a cancellation
 *   request for that payment;
 * - camt.029 (our refusal of a recall another bank sent us) and pacs.004
 *   with reason FOCR (the money of a recall we accept) become our answer
 *   to that cancellation request.
 *
 * Finventi's answers come back through the InboundMessageSink as the same
 * pacs.002, pacs.004 and camt.029 messages CENTROlink would send, so
 * screening, statuses and ledger bookings stay exactly as they are.
 */
final class FinventiTransport implements SepaTransport, SettlesInstantLater, TracksRecallRequests
{
    private const array REJECT_REASONS = ['AC01', 'AC04', 'AC06', 'AG01', 'AG02', 'AM05', 'BE04', 'MD07', 'MS02', 'MS03', 'RC01', 'RR01', 'RR02', 'RR03', 'RR04'];

    /** The reasons Finventi takes when we refuse a SEPA recall. */
    private const array RECALL_REFUSAL_REASONS = ['AC04', 'AM04', 'NOOR', 'NOAS', 'CUST', 'AGNT', 'LEGL', 'PTNA', 'RQDA', 'INDM', 'ARDT', 'NARR'];

    /**
     * The text sent with a refusal. Finventi requires one for every refused
     * SEPA recall (1 to 1300 characters) and passes it to the other bank,
     * except with ARDT, where it fills in the text itself.
     */
    private const array RECALL_REFUSAL_TEXT = [
        'AC04' => 'The account the payment was credited to is closed.',
        'AM04' => 'There is not enough money in the account to return the payment.',
        'NOOR' => 'We did not receive the original payment.',
        'NOAS' => 'The account holder did not answer our request.',
        'CUST' => 'The account holder does not agree to return the payment.',
        'AGNT' => 'The request was not made by the bank that sent the payment.',
        'LEGL' => 'The payment cannot be returned for legal reasons.',
        'NARR' => 'The payment cannot be returned.',
    ];

    /** The statuses of a received recall whose money is going back or went back. */
    private const array RECALL_RETURN_STATUSES = ['RETURNING', 'PAYMENT_RETURNED', 'CANCELLATION_COMPLETED'];

    /** The recall reasons Finventi takes for a SEPA credit transfer, ordinary or instant. */
    private const array RECALL_REASONS = ['DUPL', 'CUST', 'FRAD', 'TECH', 'AC03', 'AM09'];

    private const array RETURN_REASONS = ['AC01', 'AC04', 'AC06', 'AG01', 'AG02', 'AM04', 'AM05', 'BE04', 'FOCR', 'MD07', 'MS02', 'MS03', 'RC01', 'RR01', 'RR02', 'RR03', 'RR04'];

    public function __construct(
        private readonly MessageParser $parser,
        private readonly MessageRegistry $registry,
        private readonly FinventiClient $client,
        private readonly FinventiPaymentSender $sender,
        private readonly Container $container,
        private readonly FinventiInstantClock $clock,
    ) {
    }

    /**
     * Finventi settles an accepted instant payment a moment after our answer
     * and reports it as Completed. Only then is the customer credited.
     */
    public function isInstantSettled(SepaPayment $payment): bool
    {
        $id = FinventiIds::incomingPaymentId($payment->message_id);
        if ($id === null) {
            return false;
        }

        return SepaFinventiTransaction::query()->where('finventi_id', $id)->value('status') === 'COMPLETED';
    }

    public function submit(string $xml, SepaScheme $scheme): void
    {
        if (! (bool) config('sepa.enabled', false) || config('sepa.transport') !== 'finventi') {
            throw TransportException::notSentBecause('The Finventi connector is switched off.');
        }

        $type = $this->registry->detectMessageType($xml);

        if ($type === 'pacs.008') {
            $this->send($this->parse($xml, Pacs008::class));

            return;
        }

        if ($type === 'pacs.028') {
            $this->inquire($this->parse($xml, Pacs028::class));

            return;
        }

        if ($type === 'pacs.002') {
            $this->answer($this->parse($xml, Pacs002::class));

            return;
        }

        if ($type === 'camt.056') {
            $this->recall($this->parse($xml, Camt056::class));

            return;
        }

        if ($type === 'camt.029') {
            $this->refuseRecall($this->parse($xml, Camt029::class));

            return;
        }

        if ($type === 'pacs.004') {
            $this->acceptRecall($this->parse($xml, Pacs004::class));

            return;
        }

        throw TransportException::notSentBecause(sprintf(
            'The Finventi connector does not send %s messages yet. Make them in the Finventi dashboard.',
            $type ?? 'unrecognised',
        ));
    }

    private function send(Pacs008 $message): void
    {
        $notice = $this->sender->send(
            FinventiPaymentRequest::fromPacs008($message),
            FinventiIds::key('create', $message->messageId),
        );

        if ($notice === null) {
            // Created, but the answer could not be read: the webhook or
            // sepa:finventi-sync links it by its end-to-end id.
            return;
        }

        $payment = SepaPayment::query()
            ->where('direction', SepaDirection::Outgoing->value)
            ->where('message_id', $message->messageId)
            ->where('end_to_end_id', $message->endToEndId)
            ->first();

        $this->sync()->applyCreated($notice, $payment);
    }

    /**
     * Ask Finventi to recall a payment we sent. Finventi answers each payment
     * with ACCEPTED (a recall request now exists) or REJECTED (for example
     * because a recall is already under way), always with HTTP 200. The
     * endpoint takes no idempotency key; SepaRecallService claims the recall
     * under a row lock before it is sent, and Finventi refuses a second
     * recall of the same payment, so a repeat never makes two. The other
     * bank's answer comes back through the cancellation webhook.
     */
    private function recall(Camt056 $request): void
    {
        $payment = SepaPayment::query()
            ->where('direction', SepaDirection::Outgoing->value)
            ->where('message_id', $request->originalMessageId)
            ->where('end_to_end_id', $request->originalEndToEndId)
            ->first();
        $transaction = $payment instanceof SepaPayment
            ? SepaFinventiTransaction::query()->where('sepa_payment_uuid', $payment->uuid)->where('direction', 'OUTBOUND')->where('type', 'PAYMENT')->first()
            : null;
        if (! $transaction instanceof SepaFinventiTransaction) {
            throw TransportException::notSentBecause('This payment is not known at Finventi, so it cannot be recalled there.');
        }

        if (! in_array($request->reasonCode, self::RECALL_REASONS, true)) {
            throw TransportException::notSentBecause("Finventi does not take the recall reason {$request->reasonCode}.");
        }

        try {
            $response = $this->client->cancelPayment($transaction->finventi_id, $request->reasonCode);
        } catch (FinventiAuthFailed $e) {
            throw TransportException::notSentBecause('No Finventi token: ' . $e->getMessage());
        } catch (ConnectionException) {
            throw TransportException::outcomeUnknown('Finventi did not answer the recall in time.');
        }

        if (in_array($response->status(), [400, 401, 403, 404], true)) {
            throw TransportException::notSentBecause("Finventi refused the recall with HTTP {$response->status()}.");
        }
        if (! $response->successful()) {
            throw TransportException::outcomeUnknown("Finventi answered the recall with HTTP {$response->status()}.");
        }

        $results = $response->json('results');
        foreach (is_array($results) ? $results : [] as $result) {
            if (! is_array($result) || ($result['paymentId'] ?? null) !== $transaction->finventi_id) {
                continue;
            }

            if (($result['status'] ?? null) === 'ACCEPTED') {
                return;
            }

            $error = is_string($result['error'] ?? null) ? mb_substr($result['error'], 0, 200) : 'no reason given';
            Log::warning('SEPA: Finventi refused a recall.', ['finventi_id' => $transaction->finventi_id, 'error' => $error]);

            throw TransportException::notSentBecause("Finventi refused the recall: {$error}");
        }

        throw TransportException::outcomeUnknown('Finventi\'s answer to the recall did not name the payment.');
    }

    /**
     * True when the received recall named by our case id still waits for an
     * answer at Finventi, read from Finventi itself.
     */
    public function isRecallOpen(string $caseId): bool
    {
        return $this->recallState($caseId) === self::RECALL_OPEN;
    }

    /**
     * Where the received recall named by our case id stands, read live from
     * Finventi (GET /v1/cancellation-requests/{id}), because a webhook may
     * not have arrived yet. What the read shows is applied here too, so an
     * answer given in the dashboard is noticed at once.
     */
    public function recallState(string $caseId): string
    {
        $row = $this->incomingRecall($caseId);
        if (! $row instanceof SepaFinventiCancellation) {
            return self::RECALL_UNKNOWN;
        }

        try {
            $response = $this->client->getCancellation($row->cancellation_id);
            $body = $response->json();
            if (! $response->successful() || ! is_array($body)) {
                return self::RECALL_UNKNOWN;
            }
            $notice = FinventiCancellationNotice::fromApi($body + ['transactionId' => $row->finventi_payment_id, 'direction' => $row->direction]);
        } catch (Throwable) {
            return self::RECALL_UNKNOWN;
        }

        if ($notice->status !== $row->status) {
            $this->container->make(FinventiCancellationSync::class)->apply($notice);
        }

        return match (true) {
            in_array($notice->status, FinventiCancellationNotice::OPEN, true) => self::RECALL_OPEN,
            in_array($notice->status, self::RECALL_RETURN_STATUSES, true)     => self::RECALL_RETURNED,
            $notice->status === 'PROCESSING_FAILED'                           => self::RECALL_UNKNOWN,
            default                                                           => self::RECALL_CLOSED,
        };
    }

    /**
     * Refuse a recall another bank sent us: our camt.029 becomes a REJECTED
     * answer to the cancellation request with a reason Finventi takes and
     * the text it requires. A repeat of a refusal already made changes
     * nothing; Finventi's 409 (already answered) is checked against the
     * request itself.
     */
    private function refuseRecall(Camt029 $answer): void
    {
        $row = $this->incomingRecall($answer->caseId);
        if (! $row instanceof SepaFinventiCancellation) {
            throw TransportException::notSentBecause('This answer is not for a recall received through Finventi.');
        }
        if ($answer->status !== 'RJCR') {
            throw TransportException::notSentBecause('A recall is accepted at Finventi by sending the money back, not with a camt.029.');
        }
        if (in_array($row->status, ['REFUSING', 'CANCELLATION_REFUSED'], true)) {
            return;
        }
        if (! in_array($row->status, FinventiCancellationNotice::OPEN, true)) {
            throw TransportException::notSentBecause("The recall is {$row->status} at Finventi, so it no longer waits for a refusal.");
        }

        $reason = $answer->reasonCode !== null && in_array($answer->reasonCode, self::RECALL_REFUSAL_REASONS, true) ? $answer->reasonCode : 'NARR';

        // Finventi fills in the text for ARDT itself (the returned payment's
        // reference) and refuses a request that sends one.
        $this->respond($row, false, $reason === 'ARDT'
            ? ['rejectionReasonCode' => $reason]
            : ['rejectionReasonCode' => $reason, 'additionalInformation' => self::RECALL_REFUSAL_TEXT[$reason] ?? self::RECALL_REFUSAL_TEXT['NARR']]);
    }

    /**
     * Accept a recall another bank sent us. SepaRecallService has taken the
     * money from the customer and sends a pacs.004 with reason FOCR; at
     * Finventi that is an ACCEPTED answer to the open cancellation request,
     * after which Finventi makes the return itself. No fee is charged. A
     * payment return for any other reason is not sent through Finventi.
     */
    private function acceptRecall(Pacs004 $return): void
    {
        $id = FinventiIds::incomingPaymentId($return->originalMessageId);
        if ($return->returnReasonCode !== 'FOCR' || $id === null) {
            throw TransportException::notSentBecause('Through Finventi a received payment is sent back only as the answer to a recall.');
        }

        $rows = SepaFinventiCancellation::query()->where('finventi_payment_id', $id)->where('direction', 'INBOUND')->orderByDesc('id')->get();
        if ($rows->contains(fn (SepaFinventiCancellation $row): bool => in_array($row->status, self::RECALL_RETURN_STATUSES, true))) {
            return;
        }

        $row = $rows->first(fn (SepaFinventiCancellation $row): bool => in_array($row->status, FinventiCancellationNotice::OPEN, true));
        if (! $row instanceof SepaFinventiCancellation) {
            throw TransportException::notSentBecause('No recall of this payment waits for an answer at Finventi.');
        }

        $this->respond($row, true, ['feeAmount' => 0]);
    }

    /**
     * @param array<string, mixed> $details
     */
    private function respond(SepaFinventiCancellation $row, bool $accept, array $details): void
    {
        try {
            $response = $this->client->respondToCancellation($row->cancellation_id, $accept, $details);
        } catch (FinventiAuthFailed $e) {
            throw TransportException::notSentBecause('No Finventi token: ' . $e->getMessage());
        } catch (ConnectionException) {
            throw TransportException::outcomeUnknown('Finventi did not answer our reply to the recall in time.');
        }

        $after = $accept ? 'RETURNING' : 'REFUSING';
        if ($response->successful()) {
            $row->update(['status' => $after, 'status_changed_at' => now(), 'answered_at' => now()]);

            return;
        }

        if ($response->status() === 400) {
            // Among other things, 400 says the request no longer waits for an
            // answer. It is done when the request shows the answer we meant
            // to give (a repeat, or our first call whose answer was lost).
            $status = $this->recallStatus($row->cancellation_id);
            $done = $accept ? self::RECALL_RETURN_STATUSES : ['REFUSING', 'CANCELLATION_REFUSED'];
            if ($status !== null && in_array($status, $done, true)) {
                $row->update(['status' => $status, 'status_changed_at' => now(), 'answered_at' => $row->answered_at ?? now()]);

                return;
            }

            throw TransportException::notSentBecause('Finventi did not take our answer to the recall (HTTP 400, the recall is ' . ($status ?? 'in an unknown state') . ').');
        }

        if ($response->status() === 409) {
            throw TransportException::notSentBecause('Finventi cannot take an answer through its API for a recall of this payment\'s scheme (HTTP 409).');
        }

        if (in_array($response->status(), [401, 403, 404], true)) {
            throw TransportException::notSentBecause("Finventi refused our reply to the recall with HTTP {$response->status()}.");
        }

        throw TransportException::outcomeUnknown("Finventi answered our reply to the recall with HTTP {$response->status()}.");
    }

    private function recallStatus(int $id): ?string
    {
        try {
            $response = $this->client->getCancellation($id);
        } catch (Throwable) {
            return null;
        }

        $status = $response->successful() ? $response->json('status') : null;

        return is_string($status) ? FinventiNotice::normalise($status) : null;
    }

    private function incomingRecall(string $caseId): ?SepaFinventiCancellation
    {
        $id = FinventiIds::cancellationFromCase($caseId);

        return $id === null ? null : SepaFinventiCancellation::query()->where('cancellation_id', $id)->where('direction', 'INBOUND')->first();
    }

    /**
     * Look the payment up at Finventi and apply what it says. A payment
     * Finventi does not know stays unknown: an instant payment is never sent
     * again late.
     */
    private function inquire(Pacs028 $inquiry): void
    {
        $payment = SepaPayment::query()
            ->where('direction', SepaDirection::Outgoing->value)
            ->where('message_id', $inquiry->originalMessageId)
            ->where('end_to_end_id', $inquiry->originalEndToEndId)
            ->first();

        if (! $payment instanceof SepaPayment) {
            return;
        }

        try {
            $this->sync()->refreshOutgoing($payment, resend: false);
        } catch (Throwable $e) {
            throw TransportException::outcomeUnknown('The status of the payment could not be read from Finventi: ' . mb_substr($e->getMessage(), 0, 200));
        }
    }

    private function answer(Pacs002 $report): void
    {
        $id = FinventiIds::incomingPaymentId($report->originalMessageId);
        if ($id === null) {
            throw TransportException::notSentBecause('This answer is not for a payment received through Finventi.');
        }

        $transaction = SepaFinventiTransaction::query()->where('finventi_id', $id)->first();
        if (! $transaction instanceof SepaFinventiTransaction) {
            throw TransportException::notSentBecause("Finventi payment {$id} is not known here.");
        }

        foreach ($report->transactionStatuses as $line) {
            $accept = ($line['status'] ?? '') === 'ACSC';
            $reason = isset($line['reason_code']) && is_string($line['reason_code']) ? $line['reason_code'] : null;

            if ($transaction->status === 'PENDING_CONFIRMATION') {
                $this->confirm($transaction->finventi_id, $accept, $reason);

                continue;
            }

            if ($transaction->status === 'COMPLETED') {
                // A settled payment needs no acceptance; a refusal sends it back.
                if (! $accept) {
                    $this->returnPayment($transaction->finventi_id, $reason);
                }

                continue;
            }

            throw TransportException::notSentBecause("Finventi payment {$id} is {$transaction->status}, so it does not wait for an answer.");
        }
    }

    /**
     * Accept or reject an instant payment that waits for our decision. An
     * error answer after the call arrived (400: no longer waiting, or a
     * server error) is an unknown outcome: the payment may have settled
     * because of an earlier answer, or been rejected after its time limit.
     */
    private function confirm(int $id, bool $accept, ?string $reason): void
    {
        $rejectReason = $accept ? null : self::reason($reason, self::REJECT_REASONS);

        try {
            // While answering a webhook the call gets what is left of the five
            // seconds; otherwise its own short timeout.
            $response = $this->clock->isRunning()
                ? $this->client->answerInstantPaymentWithin($id, $accept, $rejectReason, $this->clock->secondsLeft())
                : $this->client->answerInstantPayment($id, $accept, $rejectReason);
        } catch (FinventiAuthFailed $e) {
            throw TransportException::notSentBecause('No Finventi token: ' . $e->getMessage());
        } catch (ConnectionException) {
            throw TransportException::outcomeUnknown('Finventi did not answer the confirmation in time.');
        } finally {
            if ($this->clock->isLate()) {
                Log::error('SEPA: the answer to an incoming Finventi instant payment took longer than Finventi allows.', [
                    'finventi_id' => $id,
                    'seconds'     => round($this->clock->elapsed(), 3),
                    'limit'       => (int) config('sepa.finventi.instant_limit_seconds', 5),
                ]);
            }
        }

        if ($response->successful()) {
            return;
        }

        if (in_array($response->status(), [401, 403, 404], true)) {
            throw TransportException::notSentBecause("Finventi refused the confirmation with HTTP {$response->status()}.");
        }

        throw TransportException::outcomeUnknown("Finventi answered the confirmation with HTTP {$response->status()}.");
    }

    /**
     * Refuse a payment that has already settled at Finventi by sending it
     * back. Its one idempotency key per payment means a repeated refusal
     * never returns the money twice; 409 says a return already exists.
     */
    private function returnPayment(int $id, ?string $reason): void
    {
        try {
            $response = $this->client->returnPayment($id, self::reason($reason, self::RETURN_REASONS), FinventiIds::key('return', (string) $id));
        } catch (FinventiAuthFailed $e) {
            throw TransportException::notSentBecause('No Finventi token: ' . $e->getMessage());
        } catch (ConnectionException) {
            throw TransportException::outcomeUnknown('Finventi did not answer the return in time.');
        }

        if ($response->successful() || $response->status() === 409) {
            return;
        }

        if (in_array($response->status(), [400, 401, 403, 404], true)) {
            throw TransportException::notSentBecause("Finventi refused the return with HTTP {$response->status()}.");
        }

        throw TransportException::outcomeUnknown("Finventi answered the return with HTTP {$response->status()}.");
    }

    /**
     * @param list<string> $allowed
     */
    private static function reason(?string $reason, array $allowed): string
    {
        return $reason !== null && in_array($reason, $allowed, true) ? $reason : 'MS03';
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function parse(string $xml, string $class): object
    {
        try {
            $message = $this->parser->parseXml($xml);
        } catch (Throwable) {
            throw TransportException::notSentBecause('The message could not be read, so it was not sent.');
        }

        if (! $message instanceof $class) {
            throw TransportException::notSentBecause('The message could not be read, so it was not sent.');
        }

        return $message;
    }

    /**
     * Resolved when needed: the status sync hands Finventi's answers to the
     * inbound handler, which itself uses this transport.
     */
    private function sync(): FinventiStatusSync
    {
        return $this->container->make(FinventiStatusSync::class);
    }
}

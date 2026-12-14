<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use App\Domain\ISO20022\Services\MessageParser;
use App\Domain\ISO20022\Services\MessageRegistry;
use App\Domain\ISO20022\ValueObjects\Pacs002;
use App\Domain\ISO20022\ValueObjects\Pacs008;
use App\Domain\ISO20022\ValueObjects\Pacs028;
use App\Domain\Sepa\Contracts\SepaTransport;
use App\Domain\Sepa\Contracts\SettlesInstantLater;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\TransportException;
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
 *   has already settled.
 *
 * Finventi's answers come back through the InboundMessageSink as the same
 * pacs.002 and pacs.004 messages CENTROlink would send, so screening,
 * statuses and ledger bookings stay exactly as they are. Recalls and their
 * answers are not sent through Finventi yet and are refused before anything
 * leaves.
 */
final class FinventiTransport implements SepaTransport, SettlesInstantLater
{
    private const array REJECT_REASONS = ['AC01', 'AC04', 'AC06', 'AG01', 'AG02', 'AM05', 'BE04', 'MD07', 'MS02', 'MS03', 'RC01', 'RR01', 'RR02', 'RR03', 'RR04'];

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
        $prefix = FinventiStatusSync::INCOMING_PREFIX;
        $id = str_starts_with($payment->message_id, $prefix) ? substr($payment->message_id, strlen($prefix)) : '';
        if (! ctype_digit($id)) {
            return false;
        }

        return SepaFinventiTransaction::query()->where('finventi_id', (int) $id)->value('status') === 'COMPLETED';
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

        throw TransportException::notSentBecause(sprintf(
            'The Finventi connector does not send %s messages yet. Make recalls and their answers in the Finventi dashboard.',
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
        $prefix = FinventiStatusSync::INCOMING_PREFIX;
        $id = str_starts_with($report->originalMessageId, $prefix) ? substr($report->originalMessageId, strlen($prefix)) : '';
        if (! ctype_digit($id)) {
            throw TransportException::notSentBecause('This answer is not for a payment received through Finventi.');
        }

        $transaction = SepaFinventiTransaction::query()->where('finventi_id', (int) $id)->first();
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

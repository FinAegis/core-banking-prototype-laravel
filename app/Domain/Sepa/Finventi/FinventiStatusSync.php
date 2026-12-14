<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use App\Domain\ISO20022\ValueObjects\Pacs002;
use App\Domain\ISO20022\ValueObjects\Pacs004;
use App\Domain\ISO20022\ValueObjects\Pacs008;
use App\Domain\Sepa\Contracts\InboundMessageSink;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\TransportException;
use App\Domain\Sepa\Finventi\Rails\FinventiRailRouter;
use App\Domain\Sepa\Models\SepaFinventiTransaction;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use App\Domain\Sepa\Services\SepaInboundHandler;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Applies what Finventi says about a transaction to our SEPA payments. The
 * news comes from the signed status webhook, from sepa:finventi-sync, or
 * from the status inquiry of an instant payment.
 *
 * Nothing here books money or changes a payment's status directly. Every
 * outcome is handed to the InboundMessageSink as the ISO 20022 message the
 * payment system itself would send: a pacs.002 for the status of a payment
 * we sent, a pacs.008 for a payment we receive, and a pacs.004 for a payment
 * of ours that comes back. The existing handler then screens, credits,
 * refunds and moves statuses exactly as it does for CENTROlink, and its
 * ledger references make every repeat book nothing more.
 */
final class FinventiStatusSync
{
    /** Our message id for a payment received through Finventi is this prefix and the Finventi id. */
    public const string INCOMING_PREFIX = 'FNV';

    private const string CODE = '/^[A-Z0-9]{4}$/';

    /** The schemes handled as SEPA credit transfers. Anything else goes to the operator. */
    private const array SEPA_SCHEMES = ['SEPA_CT', 'SEPA_INST'];

    /** Reading an incoming instant payment keeps this long back for the decision and the answer. */
    private const float ANSWER_RESERVE_SECONDS = 1.5;

    public function __construct(
        private readonly FinventiClient $client,
        private readonly FinventiPaymentSender $sender,
        private readonly InboundMessageSink $sink,
        private readonly SepaExceptionQueue $exceptions,
        private readonly FinventiInstantClock $clock,
        private readonly FinventiRailRouter $rails,
    ) {
    }

    /**
     * Apply one transaction state. A notice older than what we already know
     * changes nothing.
     *
     * @param array<mixed>|null $details the payment from the API, when already read
     */
    public function apply(FinventiNotice $notice, ?array $details = null): void
    {
        // Direct debits, SWIFT and T2 are handled by their own classes.
        if ($this->rails->claim($notice, $details)) {
            return;
        }

        [$transaction, $previous] = $this->record($notice);
        if ($transaction->status !== $notice->status) {
            return;
        }

        if ($notice->type === 'PAYMENT' && $notice->direction === 'OUTBOUND') {
            $this->outgoing($notice, $transaction);
        } elseif ($notice->type === 'PAYMENT' && $notice->direction === 'INBOUND') {
            $this->incoming($notice, $transaction, $previous, $details);
        } elseif ($notice->type === 'PAYMENT_RETURN' && $notice->direction === 'INBOUND' && $notice->status === 'COMPLETED') {
            $this->returned($notice, $details);
        }
    }

    /**
     * Finventi created a payment we sent: remember which payment it is, and
     * apply its status when it is already final.
     */
    public function applyCreated(FinventiNotice $notice, ?SepaPayment $payment): void
    {
        $this->record($notice, $payment?->uuid);

        // A payment held for a signature is marked at once, so that it is
        // never shown as sent.
        if (FinventiNotice::isFinalStatus($notice->status) || $notice->status === 'TO_SIGN') {
            $this->apply($notice);
        }
    }

    /**
     * Ask Finventi about an outgoing payment that has no final status. When
     * Finventi does not know it and $resend is true, an ordinary transfer is
     * created again with its original idempotency key, which returns the
     * first payment if it exists and never makes a second one. This happens
     * only within the configured retry time; after that the payment goes to
     * the operator. An instant payment is never sent again late.
     */
    public function refreshOutgoing(SepaPayment $payment, bool $resend): void
    {
        $transaction = SepaFinventiTransaction::query()->where('sepa_payment_uuid', $payment->uuid)->orderByDesc('id')->first();
        if ($transaction instanceof SepaFinventiTransaction) {
            $details = $this->details($transaction->finventi_id);
            $this->apply(FinventiNotice::fromPayment($details), $details);

            return;
        }

        $found = $this->search($payment);
        if ($found instanceof FinventiNotice) {
            $this->record($found, $payment->uuid);
            $this->apply($found);

            return;
        }

        if (! $resend || $payment->scheme !== SepaScheme::Sct) {
            return;
        }

        $submittedAt = $payment->submitted_at ?? $payment->created_at;
        if ($submittedAt->lessThan(now()->subHours(max(1, (int) config('sepa.finventi.retry_hours', 24))))) {
            $this->exceptions->openOnce('finventi_unresolved', $payment, [
                'note' => 'Finventi does not know this transfer and the time to send it again has passed. Check the Finventi dashboard; if the payment is not there, reject it to refund the customer.',
            ]);

            return;
        }

        try {
            $notice = $this->sender->send(FinventiPaymentRequest::fromPayment($payment), FinventiIds::key('create', $payment->message_id));
        } catch (TransportException $e) {
            if ($e->notSent()) {
                $this->report($payment, 'RJCT', 'NOT_SENT');
            }

            return;
        }

        if ($notice instanceof FinventiNotice) {
            $this->applyCreated($notice, $payment);
        }
    }

    private function outgoing(FinventiNotice $notice, SepaFinventiTransaction $transaction): void
    {
        $payment = $this->outgoingPayment($notice, $transaction);
        if (! $payment instanceof SepaPayment) {
            Log::info('SEPA: Finventi reported an outgoing payment that we did not send.', ['finventi_id' => $notice->id]);

            return;
        }

        if ($notice->status !== 'TO_SIGN' && ($payment->metadata['awaiting_signature'] ?? null) === true) {
            // Signed (here or in the Finventi dashboard), or finished.
            $payment->mergeMetadata(['awaiting_signature' => null]);
        }

        if ($notice->status === 'COMPLETED') {
            $this->report($payment, 'ACSC', null);
        } elseif ($notice->status === 'REJECTED') {
            $this->report($payment, 'RJCT', $this->rejectionReason($notice->id));
        } elseif ($notice->status === 'CANCELLED') {
            // Cancelled before clearing, or after an accepted recall, in
            // which case the money comes back. Either way it is refunded,
            // and a later return books nothing more.
            $this->report($payment, 'RJCT', 'CANCELLED');
        } elseif ($notice->status === 'TO_SIGN') {
            $this->awaitSignature($payment, $notice->id);
        }
    }

    /**
     * Finventi holds the payment until a second API client signs it. The
     * payment is marked, so that it is shown as not sent yet, and goes to
     * the operator, who signs it in our admin when a signing client is
     * configured, or cancels it otherwise.
     */
    private function awaitSignature(SepaPayment $payment, int $finventiId): void
    {
        if (($payment->metadata['awaiting_signature'] ?? null) !== true) {
            $payment->mergeMetadata(['awaiting_signature' => true]);
        }

        $this->exceptions->openOnce('finventi_awaiting_signature', $payment, [
            'finventi_id' => $finventiId,
            'note'        => FinventiSigning::isConfigured()
                ? 'Finventi holds this payment for a second signature. Check it and sign it with the Sign action or sepa:finventi-sign; it is not sent until then.'
                : 'Finventi holds this payment for a second signature, and a payment made through its API can be signed only through its API by a second client, which is not configured here. Cancel it with the Cancel action or sepa:finventi-sign --cancel; the customer is refunded when Finventi confirms the cancellation.',
        ]);
    }

    /**
     * @param string|null       $previous the Finventi status we knew before this notice
     * @param array<mixed>|null $details
     */
    private function incoming(FinventiNotice $notice, SepaFinventiTransaction $transaction, ?string $previous, ?array $details): void
    {
        $existing = $this->incomingPayment($notice->id);

        // An instant payment we accepted is credited when Finventi reports it
        // completed, as its incoming payment guide says. Notices before that
        // change nothing.
        if ($existing instanceof SepaPayment && $this->acceptedAwaitingSettlement($existing)) {
            $this->link($transaction, $existing);
            if ($notice->status === 'COMPLETED') {
                $this->settle($existing, $notice->id);

                return;
            }
            if (in_array($notice->status, ['PENDING_CONFIRMATION', 'ACCEPTED', 'SOME_PROBLEMS'], true)) {
                return;
            }
        }

        if (in_array($notice->status, ['PENDING_CONFIRMATION', 'COMPLETED'], true)) {
            // Already handled to the end: a repeat or the "Completed" notice
            // after our confirmation. The handler would ignore it anyway.
            if ($existing instanceof SepaPayment && $existing->status !== SepaPaymentStatus::Received) {
                $this->link($transaction, $existing);

                // We refused it while it waited for our answer, but Finventi
                // settled it anyway, as it does when it answers for a slow
                // participant. The money now sits with us and the customer
                // was not credited, because we refused the payment. Only an
                // operator can decide to send it back. A payment we refused
                // after it had settled was already returned by the transport,
                // and its status did not change here, so it is left alone.
                if ($notice->status === 'COMPLETED' && $previous !== 'COMPLETED' && $existing->status === SepaPaymentStatus::Rejected) {
                    $this->exceptions->openOnce('finventi_settled_after_reject', $existing, [
                        'finventi_id' => $notice->id,
                        'note'        => 'We refused this received payment, but Finventi settled it. The customer was not credited. Send the money back to the payer from the Finventi dashboard with a payment return.',
                    ]);
                }

                return;
            }

            // Waiting for our answer: reading the payment may use only part of
            // the five seconds, so that the answer still goes out in time.
            $details ??= $notice->status === 'PENDING_CONFIRMATION' && $this->clock->isRunning()
                ? $this->details($notice->id, $this->clock->secondsLeft(self::ANSWER_RESERVE_SECONDS))
                : $this->details($notice->id);

            // Only SEPA credit transfers are handled as such. A received
            // payment of another scheme (SWIFT, TARGET2, a direct debit) is
            // left to the operator and never credited or answered here.
            $scheme = $details['scheme'] ?? null;
            if (! is_string($scheme) || ! in_array($scheme, self::SEPA_SCHEMES, true)) {
                $this->openForFinventi('finventi_not_sepa', $notice->id, [
                    'scheme'          => is_string($scheme) ? mb_substr($scheme, 0, 20) : null,
                    'finventi_status' => $notice->status,
                    'amount_cents'    => is_int($details['instructedAmount'] ?? null) ? $details['instructedAmount'] : $notice->amountCents,
                    'note'            => 'Finventi reports a received payment that is not a SEPA credit transfer. It was not credited or answered. Handle it in the Finventi dashboard.',
                ]);

                return;
            }

            $this->sink->handle($this->pacs008($notice, $details)->toXml());

            $received = $this->incomingPayment($notice->id);
            if ($received instanceof SepaPayment) {
                $this->link($transaction, $received);
            }

            return;
        }

        if (! in_array($notice->status, ['REJECTED', 'CANCELLED'], true) || ! $existing instanceof SepaPayment) {
            return;
        }

        if ($existing->status === SepaPaymentStatus::Received) {
            // Our answer did not arrive in time, so the money never reached us.
            $existing->moveTo(SepaPaymentStatus::Rejected, ['rejected_at' => now()]);

            return;
        }

        if (in_array($existing->status, [SepaPaymentStatus::Credited, SepaPaymentStatus::Frozen], true)) {
            $this->exceptions->openOnce('finventi_incoming_rejected', $existing, [
                'finventi_id'     => $notice->id,
                'finventi_status' => $notice->status,
                'note'            => 'Finventi reports this received payment as not settled, but it was already booked. Check the nostro statement before taking the money back from the customer.',
            ]);
        }
    }

    /**
     * @param array<mixed>|null $details
     */
    private function returned(FinventiNotice $notice, ?array $details): void
    {
        $details ??= $this->details($notice->id);
        $parentId = $details['parentPaymentId'] ?? null;
        $parent = is_int($parentId) ? SepaFinventiTransaction::query()->where('finventi_id', $parentId)->first() : null;
        $payment = $parent instanceof SepaFinventiTransaction && $parent->sepa_payment_uuid !== null
            ? SepaPayment::query()->where('uuid', $parent->sepa_payment_uuid)->where('direction', SepaDirection::Outgoing->value)->first()
            : null;

        $cents = is_int($details['instructedAmount'] ?? null) ? $details['instructedAmount'] : ($notice->amountCents ?? 0);

        if (! $payment instanceof SepaPayment) {
            Log::warning('SEPA: Finventi returned a payment that we cannot match to one we sent.', ['finventi_id' => $notice->id]);
            $this->openForFinventi('finventi_return_unmatched', $notice->id, [
                'parent_finventi_id' => is_int($parentId) ? $parentId : null,
                'amount_cents'       => $cents,
                'reason_code'        => $this->code($details['originReasonCode'] ?? null),
                'note'               => 'Money came back for a payment we cannot match to one we sent. Find the original payment in the Finventi dashboard before booking anything.',
            ]);

            return;
        }

        $this->sink->handle((new Pacs004(
            messageId: FinventiIds::returnMessageId($notice->id),
            creationDateTime: new DateTimeImmutable(),
            originalMessageId: $payment->message_id,
            originalMessageType: 'pacs.008.001.08',
            originalEndToEndId: $payment->end_to_end_id,
            returnedAmount: bcdiv((string) max(0, $cents), '100', 2),
            returnedCurrency: $notice->currency ?? 'EUR',
            returnReasonCode: $this->code($details['originReasonCode'] ?? null) ?? $this->code($details['statusReason']['code'] ?? null) ?? 'NARR',
            returnReasonInfo: '',
        ))->toXml());
    }

    /**
     * Hand the status of a payment we sent to the inbound handler.
     */
    private function report(SepaPayment $payment, string $status, ?string $reason): void
    {
        $line = ['original_end_to_end_id' => $payment->end_to_end_id, 'status' => $status];
        if ($reason !== null) {
            $line['reason_code'] = $reason;
        }

        $this->sink->handle((new Pacs002(
            messageId: self::INCOMING_PREFIX . 'S' . bin2hex(random_bytes(14)),
            creationDateTime: new DateTimeImmutable(),
            originalMessageId: $payment->message_id,
            originalMessageType: 'pacs.008.001.08',
            groupStatus: $status,
            transactionStatuses: [$line],
        ))->toXml());
    }

    /**
     * A received payment as the pacs.008 the inbound handler reads. Only the
     * fields the handler stores are taken from Finventi's answer.
     *
     * @param array<mixed> $details
     */
    private function pacs008(FinventiNotice $notice, array $details): Pacs008
    {
        $cents = is_int($details['instructedAmount'] ?? null) ? $details['instructedAmount'] : ($notice->amountCents ?? 0);
        $currency = $this->text($details['instructedCurrency'] ?? null) ?? $notice->currency ?? 'EUR';
        $endToEndId = $this->text($details['endToEndId'] ?? null) ?? ($notice->endToEndId !== '' ? $notice->endToEndId : 'NOTPROVIDED');

        return new Pacs008(
            messageId: FinventiIds::incomingMessageId($notice->id),
            creationDateTime: new DateTimeImmutable(),
            numberOfTransactions: 1,
            settlementMethod: 'CLRG',
            instructingAgentBic: $this->text($details['debtor']['agent']['bic'] ?? null) ?? '',
            instructedAgentBic: (string) config('sepa.participant_bic', ''),
            endToEndId: mb_substr($endToEndId, 0, 35),
            uetr: $this->text($details['uetr'] ?? null) ?? FinventiIds::key('uetr', (string) $notice->id),
            amount: bcdiv((string) max(0, $cents), '100', 2),
            currency: mb_substr($currency, 0, 3),
            debtorName: $this->text($details['debtor']['name'] ?? null) ?? '',
            debtorIban: $this->text($details['debtor']['account']['iban'] ?? null) ?? '',
            creditorName: $this->text($details['creditor']['name'] ?? null) ?? '',
            creditorIban: $this->text($details['creditor']['account']['iban'] ?? null) ?? '',
            remittanceInfo: $this->text($details['purpose'] ?? null) ?? $this->text($details['structuredReference']['reference'] ?? null),
            localInstrument: ($details['scheme'] ?? null) === 'SEPA_INST' ? 'INST' : null,
        );
    }

    /**
     * Remember the transaction and its latest status. A status is replaced
     * only by a later one, and a final status never changes.
     *
     * A transaction seen for the first time is inserted with an insert that
     * ignores a duplicate key, and only then is the existing row locked. On
     * MySQL, locking a row that does not exist yet takes a gap lock, and two
     * notices for the same new transaction would then deadlock on their
     * inserts. Here the second notice finds the row and waits for the lock.
     *
     * @return array{0: SepaFinventiTransaction, 1: string|null} the row, and the status known before this notice (null when new)
     */
    private function record(FinventiNotice $notice, ?string $paymentUuid = null): array
    {
        $now = now();
        $inserted = SepaFinventiTransaction::query()->insertOrIgnore([
            'tenant_key'        => FinventiTenant::key(),
            'finventi_id'       => $notice->id,
            'direction'         => mb_substr($notice->direction, 0, 10),
            'type'              => mb_substr($notice->type, 0, 30),
            'status'            => mb_substr($notice->status, 0, 30),
            'sepa_payment_uuid' => $paymentUuid,
            'status_changed_at' => $now,
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);

        if ($inserted === 1) {
            return [SepaFinventiTransaction::query()->where('finventi_id', $notice->id)->firstOrFail(), null];
        }

        return DB::transaction(function () use ($notice, $paymentUuid): array {
            $row = SepaFinventiTransaction::query()->where('finventi_id', $notice->id)->lockForUpdate()->firstOrFail();
            $previous = $row->status;

            $changes = [];
            if (! FinventiNotice::isFinalStatus($row->status) && FinventiNotice::rank($notice->status) > FinventiNotice::rank($row->status)) {
                $changes = ['status' => mb_substr($notice->status, 0, 30), 'status_changed_at' => now()];
            }
            if ($paymentUuid !== null && $row->sepa_payment_uuid === null) {
                $changes['sepa_payment_uuid'] = $paymentUuid;
            }
            if ($changes !== []) {
                $row->update($changes);
            }

            return [$row, $previous];
        });
    }

    private function link(SepaFinventiTransaction $transaction, SepaPayment $payment): void
    {
        if ($transaction->sepa_payment_uuid === null) {
            $transaction->update(['sepa_payment_uuid' => $payment->uuid]);
        }
    }

    private function outgoingPayment(FinventiNotice $notice, SepaFinventiTransaction $transaction): ?SepaPayment
    {
        if ($transaction->sepa_payment_uuid !== null) {
            return SepaPayment::query()->where('uuid', $transaction->sepa_payment_uuid)->where('direction', SepaDirection::Outgoing->value)->first();
        }

        // The answer to our create call was lost: our end-to-end ids are
        // unique, so the one Finventi reports names the payment.
        if ($notice->endToEndId === '' || $notice->endToEndId === 'NOTPROVIDED') {
            return null;
        }

        $payment = SepaPayment::query()
            ->where('direction', SepaDirection::Outgoing->value)
            ->where('end_to_end_id', $notice->endToEndId)
            ->first();

        if ($payment instanceof SepaPayment) {
            $this->link($transaction, $payment);
        }

        return $payment;
    }

    /**
     * Our payment for Finventi payment $id received by the current tenant.
     */
    private function incomingPayment(int $id): ?SepaPayment
    {
        return SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->whereIn('message_id', FinventiIds::incomingMessageIds($id))->orderBy('id')->first();
    }

    private function search(SepaPayment $payment): ?FinventiNotice
    {
        $response = $this->client->findOutgoingPayments($payment->end_to_end_id);
        if (! $response->successful()) {
            throw new RuntimeException("The Finventi payment search answered HTTP {$response->status()}.");
        }

        $items = $response->json('data');
        foreach (is_array($items) ? $items : [] as $item) {
            if (! is_array($item) || ($item['endToEndId'] ?? null) !== $payment->end_to_end_id) {
                continue;
            }

            $notice = FinventiNotice::fromPayment($item);
            if ($notice->type === 'PAYMENT' && $notice->direction === 'OUTBOUND' && ($notice->amountCents === null || $notice->amountCents === $payment->amount_cents)) {
                return $notice;
            }
        }

        return null;
    }

    /**
     * The rejection reason Finventi reports. It sits in statusReason.code,
     * or in statusReason.message when the code is empty.
     */
    private function rejectionReason(int $id): ?string
    {
        try {
            $details = $this->details($id);
        } catch (Throwable) {
            return null;
        }

        return $this->code($details['statusReason']['code'] ?? null)
            ?? $this->code($details['statusReason']['message'] ?? null)
            ?? $this->code($details['originReasonCode'] ?? null);
    }

    /**
     * Instant payments we accepted that Finventi has not reported as
     * completed after the configured minutes. Each is read from Finventi once
     * more, which credits it when it has settled since; one that still has
     * not settled goes to the operator.
     */
    public function checkAcceptedInstants(): void
    {
        $before = now()->subMinutes(max(1, (int) config('sepa.finventi.instant_settle_minutes', 30)));
        $waiting = SepaPayment::query()
            ->where('direction', SepaDirection::Incoming->value)
            ->where('scheme', SepaScheme::SctInst->value)
            ->where('status', SepaPaymentStatus::Received->value)
            ->where('message_id', 'like', self::INCOMING_PREFIX . '%')
            ->lazyById(200);

        foreach ($waiting as $payment) {
            $acceptedAt = $payment->metadata['instant_accepted_at'] ?? null;
            if (! is_string($acceptedAt) || ! Carbon::parse($acceptedAt)->lessThan($before)) {
                continue;
            }

            $id = FinventiIds::incomingPaymentId($payment->message_id);
            if ($id === null) {
                // Received by another Finventi tenant.
                continue;
            }

            try {
                $details = $this->details($id);
                $this->apply(FinventiNotice::fromPayment($details), $details);
            } catch (Throwable $e) {
                Log::warning('SEPA: an accepted Finventi instant payment could not be read again.', ['finventi_id' => $id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            }

            $payment->refresh();
            if ($payment->status === SepaPaymentStatus::Received) {
                $this->exceptions->openOnce('finventi_instant_not_settled', $payment, [
                    'finventi_id' => $id,
                    'accepted_at' => $acceptedAt,
                    'note'        => 'We accepted this instant payment, but Finventi has not reported it as completed, so the customer was not credited. Check its status in the Finventi dashboard.',
                ]);
            }
        }
    }

    private function acceptedAwaitingSettlement(SepaPayment $payment): bool
    {
        return $payment->status === SepaPaymentStatus::Received
            && $payment->scheme === SepaScheme::SctInst
            && is_string($payment->metadata['instant_accepted_at'] ?? null);
    }

    /**
     * Credit an accepted instant payment that Finventi reports as completed.
     * A failure goes to the operator, and the next notice or the check of
     * accepted instant payments tries again.
     */
    private function settle(SepaPayment $payment, int $finventiId): void
    {
        if (! $this->sink instanceof SepaInboundHandler) {
            return;
        }

        try {
            $this->sink->settleAcceptedInstant($payment);
        } catch (Throwable $e) {
            $this->exceptions->openOnce('instant_settle_failed', $payment, [
                'finventi_id' => $finventiId,
                'error'       => mb_substr($e->getMessage(), 0, 500),
            ]);

            throw $e;
        }
    }

    /**
     * Open an operator case about a Finventi transaction that has no SEPA
     * payment of ours, once per transaction and case type.
     *
     * @param array<string, mixed> $details
     */
    private function openForFinventi(string $type, int $finventiId, array $details): void
    {
        $this->exceptions->openForFinventi($type, $finventiId, $details);
    }

    /**
     * @return array<mixed>
     */
    private function details(int $id, ?float $seconds = null): array
    {
        $response = $seconds === null ? $this->client->getPayment($id) : $this->client->getPaymentWithin($id, $seconds);
        $details = $response->json();
        if (! $response->successful() || ! is_array($details)) {
            throw new RuntimeException("Finventi payment {$id} could not be read (HTTP {$response->status()}).");
        }

        return $details;
    }

    private function code(mixed $value): ?string
    {
        return is_string($value) && preg_match(self::CODE, trim($value)) === 1 ? trim($value) : null;
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}

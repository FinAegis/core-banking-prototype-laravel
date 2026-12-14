<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use App\Domain\ISO20022\ValueObjects\Camt029;
use App\Domain\ISO20022\ValueObjects\Camt056;
use App\Domain\Sepa\Contracts\InboundMessageSink;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaFinventiCancellation;
use App\Domain\Sepa\Models\SepaFinventiTransaction;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Applies what Finventi says about a cancellation request (a SEPA recall).
 * The news comes from the signed cancellation webhook or from
 * sepa:finventi-sync.
 *
 * As with payments, nothing here books money directly. The other bank's
 * answer to a recall we asked for is handed to the InboundMessageSink as the
 * camt.029 the payment system would send, so SepaRecallService records it.
 * The money of an accepted recall arrives as a separate payment return,
 * which FinventiStatusSync hands over as a pacs.004 like any other return.
 * A recall another bank sends us is handed over as the camt.056 it would
 * send, so it reaches the operator's queue like any other.
 *
 * Finventi retries each webhook on its own, so notices can arrive out of
 * order. A status is replaced only by a later one, and a final status never
 * changes.
 */
final class FinventiCancellationSync
{
    private const string CODE = '/^[A-Z0-9]{4}$/';

    /** A received recall must be answered within this many business days (SEPA rulebook, as Finventi's guide says). */
    private const int ANSWER_DAYS = 15;

    /** The operator is warned this many business days before a received recall is due. */
    private const int WARN_DAYS = 3;

    /** An open recall waits for a person, so it is read again only this rarely. */
    private const int OPEN_REREAD_MINUTES = 60;

    public function __construct(
        private readonly FinventiClient $client,
        private readonly InboundMessageSink $sink,
        private readonly SepaExceptionQueue $exceptions,
    ) {
    }

    public function apply(FinventiCancellationNotice $notice): void
    {
        [$row, $previous] = $this->record($notice);

        // A received recall we accepted goes back to "in progress" when
        // Finventi could not make the return. That looks like a late notice,
        // so the request itself is read to tell the two apart.
        if ($row->status !== $notice->status && $notice->direction === 'INBOUND' && $row->status === 'RETURNING' && in_array($notice->status, FinventiCancellationNotice::OPEN, true)) {
            $this->returnFailed($row);

            return;
        }

        if ($row->status !== $notice->status || $previous === $notice->status) {
            return;
        }

        if ($notice->direction === 'OUTBOUND') {
            $this->outgoing($notice, $row);
        } elseif ($notice->direction === 'INBOUND') {
            $this->incoming($notice, $row, $previous);
        }
    }

    /**
     * Recalls we asked for whose answer did not reach us. A recall Finventi
     * may have received (our request timed out) is looked for by its payment;
     * a request that has no final status for a while is read again.
     */
    public function refresh(): void
    {
        $after = now()->subSeconds(max(30, (int) config('sepa.finventi.sync_after_seconds', 120)));
        $batch = max(1, (int) config('sepa.finventi.sync_batch_size', 200));

        // A request on its way to a final status is read again soon; one that
        // waits for a person (ours or the other bank's) only once an hour.
        $open = SepaFinventiCancellation::query()
            ->whereNotIn('status', FinventiCancellationNotice::FINAL)
            ->where(fn ($query) => $query
                ->where(fn ($moving) => $moving->whereNotIn('status', FinventiCancellationNotice::OPEN)->where('updated_at', '<=', $after))
                ->orWhere(fn ($waiting) => $waiting->whereIn('status', FinventiCancellationNotice::OPEN)->where('updated_at', '<=', now()->subMinutes(self::OPEN_REREAD_MINUTES))))
            ->orderBy('updated_at')
            ->limit($batch)
            ->get();

        foreach ($open as $row) {
            $row->touch();

            try {
                $this->apply($this->read($row->cancellation_id));
            } catch (Throwable $e) {
                Log::warning('SEPA: a Finventi recall could not be read.', ['cancellation_id' => $row->cancellation_id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }

        $this->findUnconfirmedRecalls($after, $batch);
        $this->warnBeforeDeadline();
    }

    /**
     * The last business day to answer a recall received on the given day.
     * Weekends are skipped; the TARGET2 holidays are not, so the date may be
     * a day or two early, which errs on the safe side.
     */
    public static function answerBy(Carbon $received): Carbon
    {
        return self::addBusinessDays($received->copy()->startOfDay(), self::ANSWER_DAYS);
    }

    /**
     * The other bank's answer to a recall we asked for, handed over as a
     * camt.029. A recall made in the Finventi dashboard and not through us
     * has no recall on the payment, and SepaRecallService ignores it.
     */
    private function outgoing(FinventiCancellationNotice $notice, SepaFinventiCancellation $row): void
    {
        $payment = $this->payment($row, SepaDirection::Outgoing);
        if (! $payment instanceof SepaPayment) {
            Log::info('SEPA: Finventi reported a recall of a payment that we did not send.', ['cancellation_id' => $notice->id, 'finventi_id' => $notice->paymentId]);

            return;
        }

        if ($notice->status === 'PROCESSING_FAILED') {
            $this->exceptions->openOnce('finventi_recall_failed', $payment, [
                'cancellation_id' => $notice->id,
                'note'            => 'Finventi could not process our recall of this payment. Check it in the Finventi dashboard; the recall can be made again from there.',
            ]);

            return;
        }

        if (in_array($notice->status, FinventiCancellationNotice::ACCEPTED, true)) {
            $this->answer($payment, $notice, 'CNCL', null);
        } elseif (in_array($notice->status, FinventiCancellationNotice::REFUSED, true)) {
            $this->answer($payment, $notice, 'RJCR', $this->rejectionReason($notice->id));
        }
    }

    /**
     * A recall another bank sent us. When it first appears it is handed to
     * SepaRecallService as the camt.056 the payment system would send: a
     * credited payment goes to the operator's queue, anything else is refused
     * at once. Later states only matter when someone answered the recall at
     * Finventi instead of through us.
     */
    private function incoming(FinventiCancellationNotice $notice, SepaFinventiCancellation $row, ?string $previous): void
    {
        $payment = $this->payment($row, SepaDirection::Incoming);

        if (in_array($notice->status, FinventiCancellationNotice::OPEN, true)) {
            if ($previous !== null && in_array($previous, FinventiCancellationNotice::OPEN, true)) {
                return;
            }

            if ($row->answer_by === null) {
                $row->update(['answer_by' => self::answerBy($row->created_at)]);
            }

            $this->sink->handle($this->camt056($notice, $payment)->toXml());

            return;
        }

        if (! $payment instanceof SepaPayment) {
            return;
        }

        if ($notice->status === 'PROCESSING_FAILED') {
            $this->exceptions->openOnce('finventi_recall_return_failed', $payment, [
                'cancellation_id' => $notice->id,
                'note'            => 'Finventi could not finish this recall. If we accepted it, the customer was already debited but the money may not have gone back. Check the recall in the Finventi dashboard.',
            ]);

            return;
        }

        // We answer through Finventi's API and record our own answer at once,
        // so a recall that leaves "in progress" without our answer was
        // answered in the Finventi dashboard. The customer was not debited
        // for it here.
        if ($previous !== null && in_array($previous, FinventiCancellationNotice::OPEN, true) && $this->openRecallCase($payment, $row) instanceof SepaException) {
            $this->exceptions->openOnce('finventi_recall_answered_elsewhere', $payment, [
                'cancellation_id' => $notice->id,
                'finventi_status' => $notice->status,
                'note'            => 'This recall was answered at Finventi, not through our admin. If it was accepted there, the money went back without a debit from the customer. Check it and resolve the recall case.',
            ]);
        }
    }

    /**
     * Finventi moved an accepted recall back to "in progress". When the
     * request itself confirms it, the return failed: the customer was already
     * debited, and the operator must see to the recall.
     */
    private function returnFailed(SepaFinventiCancellation $row): void
    {
        $current = $this->read($row->cancellation_id);
        if (! in_array($current->status, FinventiCancellationNotice::OPEN, true)) {
            if ($current->status !== $row->status) {
                $this->apply($current);
            }

            return;
        }

        $row->update(['status' => $current->status, 'status_changed_at' => now()]);

        $payment = $this->payment($row, SepaDirection::Incoming);
        if ($payment instanceof SepaPayment) {
            $this->exceptions->openOnce('finventi_recall_return_failed', $payment, [
                'cancellation_id' => $row->cancellation_id,
                'note'            => 'We accepted this recall and the customer was debited, but Finventi could not send the money back. Check the recall in the Finventi dashboard and accept it again there.',
            ]);
        }
    }

    /**
     * A received recall that still waits for our answer and is due within
     * a few business days goes to the operator once.
     */
    private function warnBeforeDeadline(): void
    {
        $waiting = SepaFinventiCancellation::query()
            ->where('direction', 'INBOUND')
            ->whereIn('status', FinventiCancellationNotice::OPEN)
            ->whereNotNull('answer_by')
            ->whereNotNull('sepa_payment_uuid')
            ->lazyById(200);

        foreach ($waiting as $row) {
            assert($row->answer_by instanceof Carbon);
            if (now()->startOfDay()->lessThan(self::subBusinessDays($row->answer_by->copy()->startOfDay(), self::WARN_DAYS))) {
                continue;
            }

            $payment = $this->payment($row, SepaDirection::Incoming);
            if ($payment instanceof SepaPayment) {
                $this->exceptions->openOnce('finventi_recall_deadline', $payment, [
                    'cancellation_id' => $row->cancellation_id,
                    'answer_by'       => $row->answer_by->toDateString(),
                    'note'            => 'A recall of this payment must be answered by the date shown. Accept or refuse it in the recall case.',
                ]);
            }
        }
    }

    private function openRecallCase(SepaPayment $payment, SepaFinventiCancellation $row): ?SepaException
    {
        return SepaException::query()
            ->where('type', 'recall_received')
            ->where('sepa_payment_id', $payment->id)
            ->where('status', SepaException::OPEN)
            ->whereNested(fn (QueryBuilder $query) => $query->where('details->case_id', FinventiIds::cancellationCase($row->cancellation_id)))
            ->first();
    }

    private function camt056(FinventiCancellationNotice $notice, ?SepaPayment $payment): Camt056
    {
        $caseId = FinventiIds::cancellationCase($notice->id);

        return new Camt056(
            messageId: $caseId,
            creationDateTime: new DateTimeImmutable(),
            caseId: $caseId,
            originalMessageId: $payment->message_id ?? FinventiStatusSync::INCOMING_PREFIX . $notice->paymentId,
            originalMessageType: 'pacs.008.001.08',
            originalEndToEndId: $payment->end_to_end_id ?? 'NOTPROVIDED',
            originalUetr: $payment->uetr ?? FinventiIds::key('uetr', (string) $notice->paymentId),
            amount: bcdiv((string) ($payment->amount_cents ?? 0), '100', 2),
            currency: $payment->currency ?? 'EUR',
            reasonCode: $notice->reason ?? 'NARR',
            reasonInfo: null,
        );
    }

    private static function addBusinessDays(Carbon $day, int $days): Carbon
    {
        while ($days > 0) {
            $day = $day->addDay();
            if (! $day->isWeekend()) {
                $days--;
            }
        }

        return $day;
    }

    private static function subBusinessDays(Carbon $day, int $days): Carbon
    {
        while ($days > 0) {
            $day = $day->subDay();
            if (! $day->isWeekend()) {
                $days--;
            }
        }

        return $day;
    }

    private function answer(SepaPayment $payment, FinventiCancellationNotice $notice, string $status, ?string $reason): void
    {
        $recall = $payment->metadata['recall'] ?? null;
        $caseId = is_array($recall) && is_string($recall['case_id'] ?? null) ? $recall['case_id'] : FinventiIds::cancellationCase($notice->id);

        $this->sink->handle((new Camt029(
            messageId: FinventiStatusSync::INCOMING_PREFIX . 'A' . $notice->id,
            creationDateTime: new DateTimeImmutable(),
            caseId: $caseId,
            originalMessageId: $payment->message_id,
            originalEndToEndId: $payment->end_to_end_id,
            status: $status,
            reasonCode: $reason,
        ))->toXml());
    }

    /**
     * Outgoing payments we asked to recall, where the request may have
     * reached Finventi but no cancellation is recorded here. Finventi is
     * asked for the recalls of the payment; one that is still not found an
     * hour after the request goes to the operator.
     */
    private function findUnconfirmedRecalls(Carbon $after, int $batch): void
    {
        $recalled = SepaPayment::query()
            ->where('direction', SepaDirection::Outgoing->value)
            ->where('status', SepaPaymentStatus::Settled->value)
            ->whereNotNull('metadata->recall->case_id')
            ->whereNull('metadata->recall->outcome')
            ->where('updated_at', '<=', $after)
            ->orderBy('id')
            ->limit($batch)
            ->get();

        foreach ($recalled as $payment) {
            $transaction = SepaFinventiTransaction::query()->where('sepa_payment_uuid', $payment->uuid)->where('direction', 'OUTBOUND')->where('type', 'PAYMENT')->first();
            if (! $transaction instanceof SepaFinventiTransaction) {
                continue;
            }
            if (SepaFinventiCancellation::query()->where('finventi_payment_id', $transaction->finventi_id)->where('direction', 'OUTBOUND')->exists()) {
                continue;
            }

            try {
                $found = $this->search($transaction->finventi_id);
            } catch (Throwable $e) {
                Log::warning('SEPA: the recalls of a Finventi payment could not be read.', ['finventi_id' => $transaction->finventi_id, 'error' => mb_substr($e->getMessage(), 0, 300)]);

                continue;
            }

            foreach ($found as $notice) {
                $this->apply($notice);
            }

            $requestedAt = $payment->metadata['recall']['requested_at'] ?? null;
            if ($found === [] && is_string($requestedAt) && Carbon::parse($requestedAt)->lessThan(now()->subHour())) {
                $this->exceptions->openOnce('finventi_recall_unconfirmed', $payment, [
                    'finventi_id' => $transaction->finventi_id,
                    'note'        => 'We asked Finventi to recall this payment, but the answer was lost and Finventi shows no recall for it. Check the Finventi dashboard and make the recall there if it is still wanted.',
                ]);
            }
        }
    }

    /**
     * Remember the request and its latest status. As for payments, a new row
     * is inserted with an insert that ignores a duplicate key before the
     * existing row is locked, so that two notices never deadlock.
     *
     * @return array{0: SepaFinventiCancellation, 1: string|null} the row, and the status known before this notice (null when new)
     */
    private function record(FinventiCancellationNotice $notice): array
    {
        $now = now();
        $paymentUuid = SepaFinventiTransaction::query()->where('finventi_id', $notice->paymentId)->value('sepa_payment_uuid');

        $inserted = SepaFinventiCancellation::query()->insertOrIgnore([
            'tenant_key'          => FinventiTenant::key(),
            'cancellation_id'     => $notice->id,
            'finventi_payment_id' => $notice->paymentId,
            'direction'           => $notice->direction,
            'scheme'              => $notice->scheme,
            'reason'              => $notice->reason,
            'status'              => $notice->status,
            'sepa_payment_uuid'   => is_string($paymentUuid) ? $paymentUuid : null,
            'status_changed_at'   => $now,
            'created_at'          => $now,
            'updated_at'          => $now,
        ]);

        if ($inserted === 1) {
            return [SepaFinventiCancellation::query()->where('cancellation_id', $notice->id)->firstOrFail(), null];
        }

        return DB::transaction(function () use ($notice, $paymentUuid): array {
            $row = SepaFinventiCancellation::query()->where('cancellation_id', $notice->id)->lockForUpdate()->firstOrFail();
            $previous = $row->status;

            $changes = [];
            if (! FinventiCancellationNotice::isFinalStatus($row->status) && FinventiCancellationNotice::rank($notice->status) > FinventiCancellationNotice::rank($row->status)) {
                $changes = ['status' => $notice->status, 'status_changed_at' => now()];
            }
            if (is_string($paymentUuid) && $row->sepa_payment_uuid === null) {
                $changes['sepa_payment_uuid'] = $paymentUuid;
            }
            if ($changes !== []) {
                $row->update($changes);
            }

            return [$row, $previous];
        });
    }

    private function payment(SepaFinventiCancellation $row, SepaDirection $direction): ?SepaPayment
    {
        if ($row->sepa_payment_uuid !== null) {
            return SepaPayment::query()->where('uuid', $row->sepa_payment_uuid)->where('direction', $direction->value)->first();
        }

        if ($direction === SepaDirection::Incoming) {
            $payment = SepaPayment::query()->where('direction', $direction->value)->where('message_id', FinventiStatusSync::INCOMING_PREFIX . $row->finventi_payment_id)->first();
            if ($payment instanceof SepaPayment) {
                $row->update(['sepa_payment_uuid' => $payment->uuid]);
            }

            return $payment;
        }

        return null;
    }

    private function read(int $id): FinventiCancellationNotice
    {
        $response = $this->client->getCancellation($id);
        $body = $response->json();
        if (! $response->successful() || ! is_array($body)) {
            throw new RuntimeException("Finventi recall {$id} could not be read (HTTP {$response->status()}).");
        }

        return FinventiCancellationNotice::fromApi($body);
    }

    /**
     * @return list<FinventiCancellationNotice>
     */
    private function search(int $paymentId): array
    {
        $response = $this->client->findCancellations($paymentId);
        if (! $response->successful()) {
            throw new RuntimeException("The Finventi recall search answered HTTP {$response->status()}.");
        }

        $found = [];
        $items = $response->json('result');
        foreach (is_array($items) ? $items : [] as $item) {
            if (! is_array($item)) {
                continue;
            }

            try {
                $notice = FinventiCancellationNotice::fromApi($item + ['transactionId' => $paymentId]);
            } catch (Throwable) {
                continue;
            }

            if ($notice->paymentId === $paymentId) {
                $found[] = $notice;
            }
        }

        return $found;
    }

    /**
     * Why the other bank refused our recall, when Finventi says so.
     */
    private function rejectionReason(int $id): ?string
    {
        try {
            $response = $this->client->getCancellation($id);
        } catch (Throwable) {
            return null;
        }

        $reason = $response->successful() ? $response->json('rejectionReason') : null;

        return is_string($reason) && preg_match(self::CODE, trim($reason)) === 1 ? trim($reason) : null;
    }
}

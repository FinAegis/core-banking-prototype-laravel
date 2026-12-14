<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaFinventiTransaction;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use App\Domain\Sepa\Services\SepaPaymentService;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * The daily check of our SEPA payments against Finventi's own record.
 *
 * Finventi's record is its list of payments (GET /v3/payments), not a
 * statement: the instant payment account has no camt.053 at Finventi, and
 * the list carries each payment's status, which a statement does not. The
 * list for the day is read with an hour's margin on both sides, and:
 *
 * - each SEPA payment of the day at Finventi must be one of ours, with the
 *   same amount and a matching status, and with its ledger booking. A
 *   received payment we refused but Finventi settled agrees when Finventi
 *   sent it back (a payment return that names it as its parent);
 * - each payment return Finventi completed for us that day must belong to a
 *   payment we sent, which must be returned and refunded to the customer;
 * - each of our payments that went to Finventi that day (an outgoing one by
 *   the time it was handed over, which may be days after it was made) must
 *   be in the list. One that is not is looked up at Finventi before a case
 *   is opened, because it may sit on another day of Finventi's record (a
 *   received payment found by the poll is stored up to a day late).
 *
 * Every difference opens one operator case. Nothing is booked or changed
 * here; the operator decides from the case.
 */
final class FinventiReconciliation
{
    private const array SEPA_SCHEMES = ['SEPA_CT', 'SEPA_INST'];

    private const int PAGE_SIZE = 100;

    /** Never more pages than this in one run, so a broken page token cannot loop. */
    private const int MAX_PAGES = 500;

    public function __construct(
        private readonly FinventiClient $client,
        private readonly SepaExceptionQueue $exceptions,
        private readonly SepaPaymentService $payments,
        private readonly LedgerPostingService $ledger,
    ) {
    }

    /**
     * @return array{listed: int, checked: int, cases: int}
     */
    public function run(Carbon $day): array
    {
        $start = $day->copy()->utc()->startOfDay();
        $end = $start->copy()->addDay();
        $listed = $this->list($start->copy()->subHour(), $end->copy()->addHour());

        $before = SepaException::query()->count();
        $checked = 0;

        // The received payments Finventi sent back: a payment return we made
        // names the payment as its parent.
        $sentBack = [];
        foreach ($listed as $item) {
            $ourReturn = self::normalised($item, 'type') === 'PAYMENT_RETURN' && self::normalised($item, 'direction') === 'OUTBOUND';
            if ($ourReturn && is_int($item['parentPaymentId'] ?? null) && self::normalised($item, 'status') !== 'REJECTED') {
                $sentBack[$item['parentPaymentId']] = true;
            }
        }

        foreach ($listed as $item) {
            $createdAt = is_string($item['createdAt'] ?? null) ? Carbon::parse($item['createdAt'])->utc() : null;
            if ($createdAt === null || $createdAt->lessThan($start) || ! $createdAt->lessThan($end) || ! in_array($item['scheme'] ?? null, self::SEPA_SCHEMES, true)) {
                continue;
            }

            $checked++;
            $this->checkListed($item, $sentBack);
        }

        $this->checkOurs($start, $end, $listed);

        return ['listed' => count($listed), 'checked' => $checked, 'cases' => SepaException::query()->count() - $before];
    }

    /**
     * @param array<mixed>      $item
     * @param array<int, true>  $sentBack the received payments Finventi sent back
     */
    private function checkListed(array $item, array $sentBack): void
    {
        $id = is_int($item['id'] ?? null) ? $item['id'] : 0;
        $type = self::normalised($item, 'type');
        $direction = self::normalised($item, 'direction');
        $status = self::normalised($item, 'status');
        $amount = is_int($item['amount'] ?? null) ? $item['amount'] : (is_int($item['instructedAmount'] ?? null) ? $item['instructedAmount'] : null);
        if ($id <= 0) {
            return;
        }

        if ($type === 'PAYMENT_RETURN') {
            // Money coming back for a payment we sent. A return we made is
            // checked through the received payment it sends back.
            if ($direction === 'INBOUND' && $status === 'COMPLETED') {
                $this->checkReturn($id, $item, $amount);
            }

            return;
        }

        if ($type !== 'PAYMENT') {
            return;
        }

        $payment = $this->ours($id, $direction, $item);
        if (! $payment instanceof SepaPayment) {
            // Only money that moved matters; a payment refused at Finventi
            // never reached us or never left.
            if ($status === 'COMPLETED') {
                $this->openForFinventi('finventi_recon_missing_here', $id, [
                    'direction'    => $direction,
                    'amount_cents' => $amount,
                    'note'         => 'Finventi shows a completed payment that we have no record of. Find it in the Finventi dashboard before booking anything.',
                ]);
            }

            return;
        }

        if ($amount !== null && $amount !== $payment->amount_cents) {
            $this->exceptions->openOnce('finventi_recon_amount_mismatch', $payment, [
                'finventi_id'           => $id,
                'finventi_amount_cents' => $amount,
                'our_amount_cents'      => $payment->amount_cents,
                'note'                  => 'Finventi and our record show different amounts for this payment.',
            ]);
        }

        if (! $this->statusAgrees($payment, $status) && ! $this->sentBackAfterRefusal($payment, $id, $status, $sentBack)) {
            $this->exceptions->openOnce('finventi_recon_status_mismatch', $payment, [
                'finventi_id'     => $id,
                'finventi_status' => $status,
                'our_status'      => $payment->status->value,
                'note'            => 'Finventi and our record disagree on whether this payment went through.',
            ]);
        }

        if (! $this->ledgerAgrees($payment)) {
            $this->exceptions->openOnce('finventi_recon_ledger_mismatch', $payment, [
                'finventi_id' => $id,
                'our_status'  => $payment->status->value,
                'note'        => 'The ledger booking for this payment is missing.',
            ]);
        }
    }

    /**
     * Our payments of the day that went to Finventi, which must be in its
     * list. A payment refused before it left (rejected without a Finventi
     * id) never reached Finventi and is not checked.
     *
     * @param list<array<mixed>> $listed
     */
    private function checkOurs(Carbon $start, Carbon $end, array $listed): void
    {
        $ids = [];
        foreach ($listed as $item) {
            if (is_int($item['id'] ?? null)) {
                $ids[$item['id']] = true;
            }
        }

        // An outgoing payment counts on the day it was handed to Finventi,
        // which for a payment held for screening is days after it was made.
        $outgoing = SepaPayment::query()
            ->where('direction', SepaDirection::Outgoing->value)
            ->whereIn('status', [SepaPaymentStatus::Submitted->value, SepaPaymentStatus::Unknown->value, SepaPaymentStatus::Settled->value, SepaPaymentStatus::Returned->value])
            ->where(fn ($query) => $query
                ->where(fn ($sent) => $sent->whereNotNull('submitted_at')->where('submitted_at', '>=', $start)->where('submitted_at', '<', $end))
                ->orWhere(fn ($unsent) => $unsent->whereNull('submitted_at')->where('created_at', '>=', $start)->where('created_at', '<', $end)))
            ->lazyById(200);

        foreach ($outgoing as $payment) {
            $transaction = SepaFinventiTransaction::query()->where('sepa_payment_uuid', $payment->uuid)->where('type', 'PAYMENT')->first();
            if ($transaction instanceof SepaFinventiTransaction && ! isset($ids[$transaction->finventi_id]) && $this->onAnotherDay($transaction->finventi_id, $start, $end)) {
                continue;
            }
            if (! $transaction instanceof SepaFinventiTransaction || ! isset($ids[$transaction->finventi_id])) {
                $this->exceptions->openOnce('finventi_recon_missing_there', $payment, [
                    'finventi_id' => $transaction?->finventi_id,
                    'our_status'  => $payment->status->value,
                    'note'        => 'We sent this payment, but it is not in Finventi\'s list for the day. Check the Finventi dashboard before refunding or charging anything.',
                ]);
            }
        }

        $incoming = SepaPayment::query()
            ->where('direction', SepaDirection::Incoming->value)
            ->where('message_id', 'like', FinventiStatusSync::INCOMING_PREFIX . '%')
            ->whereIn('status', [SepaPaymentStatus::Credited->value, SepaPaymentStatus::Frozen->value, SepaPaymentStatus::Returned->value])
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->lazyById(200);

        foreach ($incoming as $payment) {
            $id = FinventiIds::incomingPaymentId($payment->message_id);
            if ($id === null) {
                // Received by another Finventi tenant.
                continue;
            }
            if (! isset($ids[$id]) && ! $this->onAnotherDay($id, $start, $end)) {
                $this->exceptions->openOnce('finventi_recon_missing_there', $payment, [
                    'finventi_id' => $id,
                    'our_status'  => $payment->status->value,
                    'note'        => 'We booked this received payment, but it is not in Finventi\'s list for the day.',
                ]);
            }
        }
    }

    /**
     * @param array<mixed> $item
     */
    private function ours(int $id, string $direction, array $item): ?SepaPayment
    {
        if ($direction === 'INBOUND') {
            return SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->whereIn('message_id', FinventiIds::incomingMessageIds($id))->orderBy('id')->first();
        }

        $uuid = SepaFinventiTransaction::query()->where('finventi_id', $id)->value('sepa_payment_uuid');
        if (is_string($uuid)) {
            return SepaPayment::query()->where('uuid', $uuid)->where('direction', SepaDirection::Outgoing->value)->first();
        }

        $endToEndId = is_string($item['endToEndId'] ?? null) ? $item['endToEndId'] : '';

        return $endToEndId === '' || $endToEndId === 'NOTPROVIDED'
            ? null
            : SepaPayment::query()->where('direction', SepaDirection::Outgoing->value)->where('end_to_end_id', $endToEndId)->first();
    }

    /**
     * Whether our status fits Finventi's. A payment still on its way at
     * Finventi is not judged yet.
     */
    private function statusAgrees(SepaPayment $payment, string $status): bool
    {
        if (! FinventiNotice::isFinalStatus($status)) {
            return true;
        }

        $completed = $status === 'COMPLETED';

        return match ($payment->status) {
            SepaPaymentStatus::Settled, SepaPaymentStatus::Credited, SepaPaymentStatus::Frozen, SepaPaymentStatus::Returned => $completed,
            SepaPaymentStatus::Rejected                                                                                     => ! $completed,
            // Ours is still waiting while Finventi has finished.
            default => false,
        };
    }

    /**
     * Whether the ledger has the booking our status needs: the debit of a
     * payment we sent, the credit of a payment we credited.
     */
    private function ledgerAgrees(SepaPayment $payment): bool
    {
        if ($payment->direction === SepaDirection::Outgoing) {
            return in_array($payment->status, [SepaPaymentStatus::Rejected, SepaPaymentStatus::Pending, SepaPaymentStatus::Held], true)
                || $this->payments->hasDebit($payment);
        }

        if (in_array($payment->status, [SepaPaymentStatus::Credited, SepaPaymentStatus::Returned], true)) {
            return $this->ledger->find("sepa:in:{$payment->message_id}:{$payment->end_to_end_id}") !== null;
        }

        return true;
    }

    /**
     * @return list<array<mixed>>
     */
    private function list(Carbon $from, Carbon $to): array
    {
        $items = [];
        $token = null;
        $pages = 0;

        do {
            $response = $this->client->listPayments($from, $to, $token, self::PAGE_SIZE);
            $data = $response->json('data');
            if (! $response->successful() || ! is_array($data)) {
                throw new RuntimeException("The Finventi payment list answered HTTP {$response->status()}.");
            }

            foreach ($data as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }

            $next = $response->json('meta.nextPageToken');
            $token = is_string($next) && $next !== '' ? $next : null;
            $pages++;
        } while ($token !== null && $pages < self::MAX_PAGES);

        if ($token !== null) {
            throw new RuntimeException('The Finventi payment list for the day has more pages than one run reads.');
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $details
     */
    private function openForFinventi(string $type, int $finventiId, array $details): void
    {
        $this->exceptions->openForFinventi($type, $finventiId, $details);
    }

    /**
     * Check money Finventi returned to us: the payment we sent must be
     * returned (or rejected, when it was cancelled after a recall) and the
     * customer refunded.
     *
     * @param array<mixed> $item
     */
    private function checkReturn(int $id, array $item, ?int $amount): void
    {
        $parentId = is_int($item['parentPaymentId'] ?? null) ? $item['parentPaymentId'] : null;
        $uuid = $parentId !== null ? SepaFinventiTransaction::query()->where('finventi_id', $parentId)->value('sepa_payment_uuid') : null;
        $payment = is_string($uuid) ? SepaPayment::query()->where('uuid', $uuid)->where('direction', SepaDirection::Outgoing->value)->first() : null;

        if (! $payment instanceof SepaPayment) {
            $this->openForFinventi('finventi_recon_return_missing', $id, [
                'parent_finventi_id' => $parentId,
                'amount_cents'       => $amount,
                'note'               => 'Finventi returned money for a payment we cannot match to one we sent. Find the original payment in the Finventi dashboard before booking anything.',
            ]);

            return;
        }

        $returned = in_array($payment->status, [SepaPaymentStatus::Returned, SepaPaymentStatus::Rejected], true);
        if (! $returned || ! $this->payments->hasRefund($payment)) {
            $this->exceptions->openOnce('finventi_recon_return_missing', $payment, [
                'finventi_id'        => $id,
                'parent_finventi_id' => $parentId,
                'amount_cents'       => $amount,
                'our_status'         => $payment->status->value,
                'note'               => 'Finventi returned the money of this payment, but the payment is not marked returned or the customer was not refunded. Check the return before booking anything.',
            ]);
        }
    }

    /**
     * A received payment we refused that Finventi settled anyway agrees with
     * Finventi when the money went back: a return names it as its parent, or
     * the operator already has the case about it.
     *
     * @param array<int, true> $sentBack
     */
    private function sentBackAfterRefusal(SepaPayment $payment, int $id, string $status, array $sentBack): bool
    {
        if ($payment->direction !== SepaDirection::Incoming || $payment->status !== SepaPaymentStatus::Rejected || $status !== 'COMPLETED') {
            return false;
        }

        return isset($sentBack[$id])
            || SepaException::query()->where('type', 'finventi_settled_after_reject')->where('sepa_payment_id', $payment->id)->exists();
    }

    /**
     * True when Finventi has payment $id, created outside the given day. A
     * payment Finventi does not know (404) is false; any other failure stops
     * the run, so that nothing is reported on a guess.
     */
    private function onAnotherDay(int $id, Carbon $start, Carbon $end): bool
    {
        $response = $this->client->getPayment($id);
        if ($response->status() === 404) {
            return false;
        }
        $createdAt = $response->json('createdAt');
        if (! $response->successful() || ! is_string($createdAt)) {
            throw new RuntimeException("Finventi payment {$id} could not be read (HTTP {$response->status()}).");
        }

        $created = Carbon::parse($createdAt)->utc();

        return $created->lessThan($start) || ! $created->lessThan($end);
    }

    /**
     * @param array<mixed> $item
     */
    private static function normalised(array $item, string $field): string
    {
        return is_string($item[$field] ?? null) ? FinventiNotice::normalise($item[$field]) : '';
    }
}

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
use Illuminate\Database\Query\Builder as QueryBuilder;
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
 *   same amount and a matching status, and with its ledger booking;
 * - each of our payments of the day that went to Finventi must be in the
 *   list.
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

        foreach ($listed as $item) {
            $createdAt = is_string($item['createdAt'] ?? null) ? Carbon::parse($item['createdAt'])->utc() : null;
            if ($createdAt === null || $createdAt->lessThan($start) || ! $createdAt->lessThan($end) || ! in_array($item['scheme'] ?? null, self::SEPA_SCHEMES, true)) {
                continue;
            }

            $checked++;
            $this->checkListed($item);
        }

        $this->checkOurs($start, $end, $listed);

        return ['listed' => count($listed), 'checked' => $checked, 'cases' => SepaException::query()->count() - $before];
    }

    /**
     * @param array<mixed> $item
     */
    private function checkListed(array $item): void
    {
        $id = is_int($item['id'] ?? null) ? $item['id'] : 0;
        $type = is_string($item['type'] ?? null) ? FinventiNotice::normalise($item['type']) : '';
        $direction = is_string($item['direction'] ?? null) ? FinventiNotice::normalise($item['direction']) : '';
        $status = is_string($item['status'] ?? null) ? FinventiNotice::normalise($item['status']) : '';
        $amount = is_int($item['amount'] ?? null) ? $item['amount'] : (is_int($item['instructedAmount'] ?? null) ? $item['instructedAmount'] : null);
        if ($id <= 0 || $type !== 'PAYMENT') {
            // Payment returns are checked through the payment they return.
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

        if (! $this->statusAgrees($payment, $status)) {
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

        $outgoing = SepaPayment::query()
            ->where('direction', SepaDirection::Outgoing->value)
            ->whereIn('status', [SepaPaymentStatus::Submitted->value, SepaPaymentStatus::Unknown->value, SepaPaymentStatus::Settled->value, SepaPaymentStatus::Returned->value])
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->lazyById(200);

        foreach ($outgoing as $payment) {
            $transaction = SepaFinventiTransaction::query()->where('sepa_payment_uuid', $payment->uuid)->where('type', 'PAYMENT')->first();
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
            $id = substr($payment->message_id, strlen(FinventiStatusSync::INCOMING_PREFIX));
            if (! ctype_digit($id) || ! isset($ids[(int) $id])) {
                $this->exceptions->openOnce('finventi_recon_missing_there', $payment, [
                    'finventi_id' => ctype_digit($id) ? (int) $id : null,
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
            return SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('message_id', FinventiStatusSync::INCOMING_PREFIX . $id)->first();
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
        if (SepaException::query()->where('type', $type)->whereNested(fn (QueryBuilder $query) => $query->where('details->finventi_id', $finventiId))->exists()) {
            return;
        }

        $this->exceptions->open($type, null, ['finventi_id' => $finventiId] + $details);
    }
}

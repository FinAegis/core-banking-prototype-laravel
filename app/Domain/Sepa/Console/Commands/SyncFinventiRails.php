<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Finventi\FinventiNotice;
use App\Domain\Sepa\Finventi\FinventiStatusSync;
use App\Domain\Sepa\Finventi\Rails\FinventiDirectDebitCollections;
use App\Domain\Sepa\Finventi\Rails\FinventiRailClient;
use App\Domain\Sepa\Finventi\Rails\FinventiRails;
use App\Domain\Sepa\Finventi\Rails\FinventiReceivedCredits;
use App\Domain\Sepa\Finventi\Rails\FinventiSwiftPayments;
use App\Domain\Sepa\Models\SepaFinventiTransaction;
use App\Domain\Sepa\Models\SepaPayment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * The fallback for missed webhooks and lost answers on the other Finventi
 * rails (SEPA Direct Debit, SWIFT, T2), run every minute. It:
 *
 * 1. lists the payments of each rail that is on and that only reach us by
 *    webhook otherwise: direct debits against our customers, and received
 *    SWIFT and T2 payments (including those waiting for our review);
 * 2. looks up our collections and SWIFT transfers whose create answer was
 *    lost, and sends them again with the same idempotency key within the
 *    retry time;
 * 3. checks received payments that wait for a screening answer or a return
 *    again;
 * 4. books what a recent final payment still misses, such as a refund after
 *    a crash. Every booking has its own reference, so nothing books twice.
 *
 * Returns at once unless SEPA runs on the Finventi transport.
 */
final class SyncFinventiRails extends Command
{
    private const int BATCH = 100;

    private const int MAX_PAGES = 10;

    protected $signature = 'sepa:finventi-rails-sync';

    protected $description = 'Check direct debits, SWIFT and T2 payments at Finventi that have no final answer yet';

    public function handle(
        FinventiRailClient $client,
        FinventiStatusSync $sync,
        FinventiDirectDebitCollections $collections,
        FinventiSwiftPayments $swift,
        FinventiReceivedCredits $received,
    ): int {
        if (! FinventiRails::finventiOn()) {
            return self::SUCCESS;
        }

        $this->poll($client, $sync);
        $this->lostAnswers($collections, $swift);
        $this->waitingReceived($received);
        $this->finishBookings($collections, $swift);

        return self::SUCCESS;
    }

    private function poll(FinventiRailClient $client, FinventiStatusSync $sync): void
    {
        $lists = array_filter([
            FinventiRails::debitsOn() ? ['OUTBOUND', 'SEPA_DD'] : null,
            FinventiRails::swiftOn() ? ['INBOUND', 'SWIFT'] : null,
            FinventiRails::t2On() ? ['INBOUND', 'T2'] : null,
        ]);
        $from = now()->subHours(max(1, (int) config('sepa.finventi.incoming_lookback_hours', 24)));

        foreach ($lists as [$direction, $scheme]) {
            $token = null;
            $pages = 0;

            try {
                do {
                    $response = $client->listPayments($direction, $scheme, $from, $token, self::BATCH);
                    $items = $response->json('data');
                    if (! $response->successful() || ! is_array($items)) {
                        throw new InvalidArgumentException("The Finventi payment list answered HTTP {$response->status()}.");
                    }

                    foreach ($items as $item) {
                        $this->applyListed($sync, $item);
                    }

                    $next = $response->json('meta.nextPageToken');
                    $token = is_string($next) && $next !== '' ? $next : null;
                    $pages++;
                } while ($token !== null && $pages < self::MAX_PAGES);
            } catch (Throwable $e) {
                Log::warning('SEPA: the Finventi list of payments could not be read.', ['scheme' => $scheme, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }
    }

    private function applyListed(FinventiStatusSync $sync, mixed $item): void
    {
        if (! is_array($item)) {
            return;
        }

        try {
            $notice = FinventiNotice::fromPayment($item);
        } catch (InvalidArgumentException) {
            return;
        }

        // Known with this status already: nothing new to apply.
        $known = SepaFinventiTransaction::query()
            ->where('finventi_id', $notice->id)
            ->where('status', $notice->status)
            ->whereNotNull('sepa_payment_uuid')
            ->exists();
        if ($known && FinventiNotice::isFinalStatus($notice->status)) {
            return;
        }

        try {
            $sync->apply($notice);
        } catch (Throwable $e) {
            Log::warning('SEPA: a Finventi payment could not be applied; the next run tries again.', ['finventi_id' => $notice->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
        }
    }

    private function lostAnswers(FinventiDirectDebitCollections $collections, FinventiSwiftPayments $swift): void
    {
        $after = now()->subSeconds(max(30, (int) config('sepa.finventi.sync_after_seconds', 120)));
        $stuck = now()->subMinutes((int) config('sepa.exceptions.stuck_pending_minutes', 15));

        $due = SepaPayment::query()
            ->where('direction', SepaDirection::Outgoing->value)
            ->whereIn('scheme', [SepaScheme::SddCore->value, SepaScheme::Swift->value])
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->where('status', SepaPaymentStatus::Submitted->value)->where('updated_at', '<=', $after))
                ->orWhere(fn ($q) => $q->where('status', SepaPaymentStatus::Pending->value)->where('updated_at', '<=', $stuck)))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('sepa_finventi_transactions')->whereColumn('sepa_finventi_transactions.sepa_payment_uuid', 'sepa_payments.uuid'))
            ->orderBy('id')
            ->limit(self::BATCH)
            ->get();

        foreach ($due as $payment) {
            try {
                if (FinventiDirectDebitCollections::isCollection($payment)) {
                    $collections->refresh($payment);
                } elseif ($payment->scheme === SepaScheme::Swift) {
                    $swift->refresh($payment);
                }
            } catch (Throwable $e) {
                Log::warning('SEPA: a Finventi rail payment could not be checked.', ['sepa_payment' => $payment->uuid, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }
    }

    private function waitingReceived(FinventiReceivedCredits $received): void
    {
        $due = SepaPayment::query()
            ->where('direction', SepaDirection::Incoming->value)
            ->whereIn('scheme', [SepaScheme::Swift->value, SepaScheme::T2->value])
            ->where('status', SepaPaymentStatus::Received->value)
            ->where('updated_at', '<=', now()->subMinutes(2))
            ->orderBy('id')
            ->limit(self::BATCH)
            ->get();

        foreach ($due as $payment) {
            try {
                $received->retry($payment);
            } catch (Throwable $e) {
                Log::warning('SEPA: a received Finventi payment could not be checked.', ['sepa_payment' => $payment->uuid, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }
    }

    private function finishBookings(FinventiDirectDebitCollections $collections, FinventiSwiftPayments $swift): void
    {
        $recent = now()->subDays((int) config('sepa.exceptions.refund_scan_days', 7));

        $payments = SepaPayment::query()
            ->where('direction', SepaDirection::Outgoing->value)
            ->whereIn('scheme', [SepaScheme::SddCore->value, SepaScheme::Swift->value])
            ->whereIn('status', [SepaPaymentStatus::Settled->value, SepaPaymentStatus::Rejected->value, SepaPaymentStatus::Returned->value])
            ->where('updated_at', '>=', $recent)
            ->lazyById(200);

        foreach ($payments as $payment) {
            try {
                $payment->scheme === SepaScheme::Swift ? $swift->finishBookings($payment) : $collections->finishBookings($payment);
            } catch (Throwable $e) {
                Log::warning('SEPA: a Finventi rail booking could not be finished.', ['sepa_payment' => $payment->uuid, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }
    }
}

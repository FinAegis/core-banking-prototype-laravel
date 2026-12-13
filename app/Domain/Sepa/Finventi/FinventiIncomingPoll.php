<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use App\Domain\Sepa\Models\SepaFinventiTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Reads the payments and payment returns we received through Finventi, so
 * that one whose webhook never arrived is still handled. Webhooks can be
 * missed for good: Finventi drops pending retries when a webhook is turned
 * off, and a wrong key version makes every delivery fail.
 *
 * Each run lists what Finventi created since a stored cursor, less an
 * overlap, and applies every payment with a final status through
 * FinventiStatusSync::apply, the same path a webhook takes. That path books
 * a received payment once, so a payment seen again in a later run changes
 * nothing. A payment that is not final yet, or that failed to apply, holds
 * the cursor back so that a later run sees it again.
 */
final class FinventiIncomingPoll
{
    private const int PAGE_SIZE = 100;

    private const int MAX_PAGES = 50;

    public function __construct(
        private readonly FinventiClient $client,
        private readonly FinventiStatusSync $sync,
    ) {
    }

    /**
     * @return int the number of final payments handed to the status sync
     */
    public function run(): int
    {
        $startedAt = now()->utc();
        $lookback = $startedAt->copy()->subHours(max(1, (int) config('sepa.finventi.incoming_lookback_hours', 24)));
        $from = $this->cursor($lookback)->subMinutes(max(1, (int) config('sepa.finventi.incoming_overlap_minutes', 30)));

        $hold = null;
        $applied = 0;
        $token = null;
        $pages = 0;

        do {
            $response = $this->client->listIncomingPayments($from, $token, self::PAGE_SIZE);
            $items = $response->json('data');
            if (! $response->successful() || ! is_array($items)) {
                throw new RuntimeException("The Finventi list of received payments answered HTTP {$response->status()}.");
            }

            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }

                try {
                    $notice = FinventiNotice::fromPayment($item);
                } catch (InvalidArgumentException) {
                    continue;
                }

                if ($notice->direction !== 'INBOUND' || ! in_array($notice->type, ['PAYMENT', 'PAYMENT_RETURN'], true)) {
                    continue;
                }

                if (! FinventiNotice::isFinalStatus($notice->status)) {
                    // Wait for its final status in a later run.
                    $hold = $this->earliest($hold, $this->createdAt($item, $from));

                    continue;
                }

                if ($this->alreadyHandled($notice)) {
                    continue;
                }

                try {
                    $this->sync->apply($notice);
                    $applied++;
                } catch (Throwable $e) {
                    $hold = $this->earliest($hold, $this->createdAt($item, $from));
                    Log::warning('SEPA: a payment received through Finventi could not be handled; the next run tries again.', [
                        'finventi_id' => $notice->id,
                        'error'       => mb_substr($e->getMessage(), 0, 300),
                    ]);
                }
            }

            $next = $response->json('meta.nextPageToken');
            $token = is_string($next) && $next !== '' ? $next : null;
            $pages++;
        } while ($token !== null && $pages < self::MAX_PAGES);

        if ($token !== null) {
            // The oldest pages were not read, so the cursor stays where it is.
            Log::warning('SEPA: more payments were received through Finventi than one run reads; the next run reads them again.', ['pages' => $pages]);

            return $applied;
        }

        $cursor = $hold ?? $startedAt;
        Cache::forever($this->cursorKey(), ($cursor->lessThan($lookback) ? $lookback : $cursor)->format(DATE_ATOM));

        return $applied;
    }

    /**
     * A payment whose final status we already know and that is linked to one
     * of our payments was handled by an earlier webhook or run.
     */
    private function alreadyHandled(FinventiNotice $notice): bool
    {
        return SepaFinventiTransaction::query()
            ->where('finventi_id', $notice->id)
            ->where('status', $notice->status)
            ->whereNotNull('sepa_payment_uuid')
            ->exists();
    }

    private function cursor(Carbon $lookback): Carbon
    {
        $stored = Cache::get($this->cursorKey());

        try {
            $cursor = is_string($stored) ? Carbon::parse($stored)->utc() : $lookback->copy();
        } catch (Throwable) {
            $cursor = $lookback->copy();
        }

        return $cursor->lessThan($lookback) ? $lookback->copy() : $cursor;
    }

    private function cursorKey(): string
    {
        return 'sepa:finventi:incoming-cursor:' . hash('sha256', config('sepa.finventi.api_url', '') . '|' . config('sepa.finventi.tenant_id', ''));
    }

    /**
     * @param array<mixed> $item
     */
    private function createdAt(array $item, Carbon $fallback): Carbon
    {
        $value = $item['createdAt'] ?? null;

        try {
            return is_string($value) && $value !== '' ? Carbon::parse($value)->utc() : $fallback->copy();
        } catch (Throwable) {
            return $fallback->copy();
        }
    }

    private function earliest(?Carbon $current, Carbon $candidate): Carbon
    {
        return $current === null || $candidate->lessThan($current) ? $candidate : $current;
    }
}

<?php

/**
 * ProjectRevenueOutbox — Plan B Backend-Q3 outbox worker.
 *
 * Reads `pending` rows from revenue_outbox_events, projects them into
 * revenue_events, marks delivered. Idempotent on (source_type, source_event_id);
 * a re-run on a delivered row is a no-op.
 *
 * Slice 1 keeps this simple — sequential sweep mode + per-row mode. Slice 4
 * fans out via per-row dispatch on top of the cue infrastructure.
 *
 * @see docs/adr/0002-revenue-projection-dual-upstream.md
 */

declare(strict_types=1);

namespace App\Domain\Subscription\Jobs;

use App\Domain\Subscription\Models\RevenueEvent;
use App\Domain\Subscription\Models\RevenueOutboxEvent;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ProjectRevenueOutbox implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    public int $backoff = 30;

    public function __construct(public readonly ?int $rowId = null)
    {
    }

    public function handle(): void
    {
        if ($this->rowId !== null) {
            $this->processRow($this->rowId);

            return;
        }

        $maxAttempts = (int) config('subscription.outbox.max_attempts', 5);

        RevenueOutboxEvent::query()
            ->where('status', RevenueOutboxEvent::STATUS_PENDING)
            ->where('attempts', '<', $maxAttempts)
            ->orderBy('created_at')
            ->chunkById(100, function ($rows): void {
                foreach ($rows as $row) {
                    $this->processRow((int) $row->id);
                }
            });
    }

    private function processRow(int $rowId): void
    {
        DB::transaction(function () use ($rowId): void {
            /** @var RevenueOutboxEvent|null $row */
            $row = RevenueOutboxEvent::query()->lockForUpdate()->find($rowId);

            if ($row === null || $row->status === RevenueOutboxEvent::STATUS_DELIVERED) {
                return;
            }

            $row->forceFill(['attempts' => $row->attempts + 1])->save();

            try {
                $eventType = $this->mapOutboxKindToRevenueEvent($row->source_type, $row->event_kind);

                if ($eventType === null) {
                    Log::info('revenue_outbox.unmapped_event', [
                        'source_type' => $row->source_type,
                        'event_kind'  => $row->event_kind,
                    ]);

                    $row->forceFill([
                        'status'       => RevenueOutboxEvent::STATUS_DELIVERED,
                        'delivered_at' => now(),
                    ])->save();

                    return;
                }

                $payload = $row->payload;
                $userId = isset($payload['userId']) && is_int($payload['userId']) ? $payload['userId'] : null;
                $aggregateId = isset($payload['aggregateId']) ? (string) $payload['aggregateId'] : null;
                $amount = isset($payload['amount']) ? (int) $payload['amount'] : 0;
                $decimals = isset($payload['decimals']) ? (int) $payload['decimals'] : 2;
                $denomination = isset($payload['denomination']) ? (string) $payload['denomination'] : 'EUR';
                $emittedAt = isset($payload['emittedAt']) ? (string) $payload['emittedAt'] : now()->toIso8601String();

                // Idempotent insert. uniq_revenue_event_source covers
                // (source_type, source_event_id, event_type).
                $event = RevenueEvent::query()->updateOrCreate(
                    [
                        'source_type'     => $row->source_type,
                        'source_event_id' => $row->source_event_id,
                        'event_type'      => $eventType,
                    ],
                    [
                        'user_id'      => $userId,
                        'user_id_hash' => $userId !== null
                            ? hash_hmac('sha256', (string) $userId, (string) config('app.key'))
                            : null,
                        'aggregate_id'        => $aggregateId,
                        'amount'              => $amount,
                        'amount_decimals'     => $decimals,
                        'amount_denomination' => $denomination,
                        'payload'             => $payload,
                        'emitted_at'          => $emittedAt,
                    ]
                );

                $row->forceFill([
                    'status'       => RevenueOutboxEvent::STATUS_DELIVERED,
                    'delivered_at' => now(),
                ])->save();

                // Slice 4 — F-22: increment lifetime_spend_cents for AMLD5 threshold tracking.
                // Only positive amounts (subscriptions, renewals) count; refunds are negative
                // and should not decrement (lifetime gross spend per AMLD5 is unidirectional).
                // Counted once per income event (a redelivered event adds nothing), and
                // only for EUR amounts, scaled to cents: store purchases arrive in the
                // buyer's currency with 3 (Apple) or 6 (Google) decimals.
                $cents = $denomination === 'EUR' ? self::toCents($amount, $decimals) : 0;
                if ($event->wasRecentlyCreated && $userId !== null && $cents > 0) {
                    User::where('id', $userId)->increment('lifetime_spend_cents', $cents);
                }
            } catch (Throwable $e) {
                Log::error('revenue_outbox.project_failed', [
                    'row_id'   => $rowId,
                    'error'    => $e->getMessage(),
                    'attempts' => $row->attempts,
                ]);

                if ($row->attempts >= (int) config('subscription.outbox.max_attempts', 5)) {
                    $row->forceFill([
                        'status'        => RevenueOutboxEvent::STATUS_FAILED,
                        'failed_reason' => $e->getMessage(),
                    ])->save();
                }
            }
        });
    }

    private function mapOutboxKindToRevenueEvent(string $sourceType, string $eventKind): ?string
    {
        if ($sourceType === RevenueOutboxEvent::SOURCE_STRIPE) {
            return match ($eventKind) {
                'customer.subscription.created' => RevenueEvent::TYPE_SUBSCRIPTION_INITIAL,
                'invoice.payment_succeeded'     => RevenueEvent::TYPE_SUBSCRIPTION_RENEWAL,
                'charge.refunded'               => RevenueEvent::TYPE_REFUND,
                default                         => null,
            };
        }

        // App Store and Google Play purchases. A paid resubscribe and an
        // upgrade are new purchases. A reactivation (renewal turned back on)
        // and an expiry move no money, so they stay unmapped.
        if ($sourceType === RevenueOutboxEvent::SOURCE_APPLE_IAP || $sourceType === RevenueOutboxEvent::SOURCE_GOOGLE_PLAY) {
            return match ($eventKind) {
                'iap_subscription_initial',
                'iap_subscription_resubscribed',
                'iap_subscription_upgraded' => RevenueEvent::TYPE_SUBSCRIPTION_INITIAL,
                'iap_subscription_renewal'  => RevenueEvent::TYPE_SUBSCRIPTION_RENEWAL,
                'iap_refund'                => RevenueEvent::TYPE_REFUND,
                default                     => null,
            };
        }

        return null;
    }

    /**
     * An amount in smallest units with $decimals decimals, in whole cents
     * (rounded down).
     */
    private static function toCents(int $amount, int $decimals): int
    {
        if ($decimals <= 2) {
            return $amount * (10 ** (2 - max(0, $decimals)));
        }

        return (int) bcdiv((string) $amount, bcpow('10', (string) ($decimals - 2)), 0);
    }
}

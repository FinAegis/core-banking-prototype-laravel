<?php

/**
 * IapSubscriptionEvent — append-only event store for the IAP custom path.
 *
 * Backed by `iap_subscription_events`. One row per state-changing event
 * (initial purchase, renewal, lapse, refund, etc). Spatie-style schema —
 * unique on (aggregate_uuid, aggregate_version) so concurrent appenders
 * fail loudly instead of silently corrupting the stream.
 *
 * @see docs/superpowers/specs/2026-05-10-slice-2-iap-design.md §5.2
 */

declare(strict_types=1);

namespace App\Domain\Subscription\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property string                    $id
 * @property string                    $aggregate_uuid
 * @property int                       $aggregate_version
 * @property string                    $event_class
 * @property array<string, mixed>      $event_payload
 * @property array<string, mixed>      $metadata
 * @property Carbon $created_at
 */
final class IapSubscriptionEvent extends Model
{
    use HasUuids;

    protected $table = 'iap_subscription_events';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'id',
        'aggregate_uuid',
        'aggregate_version',
        'event_class',
        'event_payload',
        'metadata',
        'created_at',
    ];

    /**
     * Adds the next event of a subscription. Call it inside a transaction.
     *
     * The subscription row is locked first, so two writers take turns even
     * when the subscription has no event yet. Without that the second one
     * would count the same version, and the unique key would refuse its event.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function record(IapSubscription $subscription, string $eventClass, array $payload): self
    {
        IapSubscription::query()->whereKey($subscription->id)->lockForUpdate()->first(['id']);

        // A locking read: on MySQL a plain one may still show the state from
        // before the lock.
        $last = self::query()
            ->where('aggregate_uuid', $subscription->id)
            ->orderByDesc('aggregate_version')
            ->lockForUpdate()
            ->first(['id', 'aggregate_version']);

        return self::query()->create([
            'id'                => (string) Str::uuid(),
            'aggregate_uuid'    => $subscription->id,
            'aggregate_version' => ($last->aggregate_version ?? 0) + 1,
            'event_class'       => $eventClass,
            'event_payload'     => $payload,
            'metadata'          => [
                'recordedAt' => now()->toIso8601String(),
                'store'      => $subscription->store,
            ],
            'created_at' => Carbon::now()->format('Y-m-d H:i:s.u'),
        ]);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'event_payload'     => 'array',
            'metadata'          => 'array',
            'aggregate_version' => 'integer',
            'created_at'        => 'datetime',
        ];
    }
}

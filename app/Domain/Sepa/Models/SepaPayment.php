<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use App\Domain\Sepa\Aggregates\SepaPaymentAggregate;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Events\SepaPaymentUpdated;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * One SEPA credit transfer, sent or received.
 *
 * @property int $id
 * @property string $uuid
 * @property SepaDirection $direction
 * @property SepaScheme $scheme
 * @property SepaPaymentStatus $status
 * @property string|null $account_uuid
 * @property int|null $user_id
 * @property int $amount_cents
 * @property string $currency
 * @property string $debtor_name
 * @property string $debtor_iban
 * @property string $creditor_name
 * @property string $creditor_iban
 * @property string|null $creditor_bic
 * @property string|null $remittance_info
 * @property string $end_to_end_id
 * @property string $message_id
 * @property string $uetr
 * @property string|null $idempotency_key
 * @property string|null $reason_code
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $submitted_at
 * @property Carbon|null $settled_at
 * @property Carbon|null $rejected_at
 * @property Carbon $created_at
 */
class SepaPayment extends Model
{
    protected $table = 'sepa_payments';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        // The first event of the payment's stream. Rows are created through
        // open(), so the row and its first event are written together.
        static::created(function (self $payment): void {
            SepaPaymentAggregate::retrieve($payment->uuid)
                ->recordStatusChange(null, $payment->status->value, $payment->reason_code)
                ->persist();
        });
    }

    /**
     * Create a payment row together with the first event of its stream, in
     * one transaction on the default connection.
     *
     * @param array<string, mixed> $attributes
     */
    public static function open(array $attributes): self
    {
        return DB::transaction(fn (): self => self::query()->create($attributes));
    }

    /**
     * Add keys to the payment's metadata. Metadata is informational (deadlines,
     * inquiry times, recall details); state changes go through moveTo().
     *
     * @param array<string, mixed> $values
     */
    public function mergeMetadata(array $values): void
    {
        DB::transaction(function () use ($values): void {
            $row = self::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            $row->metadata = array_merge($row->metadata ?? [], $values);
            $row->save();
        });

        $this->refresh();
    }

    protected function casts(): array
    {
        return [
            'direction'    => SepaDirection::class,
            'scheme'       => SepaScheme::class,
            'status'       => SepaPaymentStatus::class,
            'amount_cents' => 'integer',
            'metadata'     => 'array',
            'submitted_at' => 'datetime',
            'settled_at'   => 'datetime',
            'rejected_at'  => 'datetime',
        ];
    }

    /**
     * Move to the next state only if the row is still in the state this model
     * was read in. Returns false when another worker moved it first.
     *
     * @param array<string, mixed> $attributes
     */
    public function moveTo(SepaPaymentStatus $next, array $attributes = []): bool
    {
        if (! $this->status->canMoveTo($next)) {
            throw new LogicException("A SEPA payment cannot move from {$this->status->value} to {$next->value}.");
        }

        $from = $this->status;
        $values = array_merge($attributes, ['status' => $next->value, 'updated_at' => now()]);

        // The row update and the stream event are written together: a lost
        // race records nothing, and a failed event write keeps the old state.
        $moved = DB::transaction(function () use ($from, $next, $values): bool {
            $updated = self::query()->whereKey($this->id)->where('status', $from->value)->toBase()->update($values) === 1;

            if ($updated) {
                $reason = $values['reason_code'] ?? null;
                SepaPaymentAggregate::retrieve($this->uuid)
                    ->recordStatusChange($from->value, $next->value, is_string($reason) ? $reason : null)
                    ->persist();
            }

            return $updated;
        });

        if ($moved) {
            $this->refresh();

            if ($this->user_id !== null) {
                SepaPaymentUpdated::dispatch($this);
            }
        }

        return $moved;
    }
}

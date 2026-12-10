<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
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

        $values = array_merge($attributes, ['status' => $next->value, 'updated_at' => now()]);
        $moved = self::query()->whereKey($this->id)->where('status', $this->status->value)->toBase()->update($values) === 1;

        if ($moved) {
            $this->refresh();
        }

        return $moved;
    }
}

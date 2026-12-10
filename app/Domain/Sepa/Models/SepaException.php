<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One case in the operator exception queue: something about a SEPA payment
 * that a person has to look at.
 *
 * @property int $id
 * @property string $uuid
 * @property string $type
 * @property int|null $sepa_payment_id
 * @property string $status
 * @property bool|null $open_marker
 * @property array<string, mixed>|null $details
 * @property string|null $note
 * @property int|null $resolved_by
 * @property Carbon|null $resolved_at
 * @property Carbon $created_at
 * @property-read SepaPayment|null $payment
 */
class SepaException extends Model
{
    public const string OPEN = 'open';

    public const string RESOLVED = 'resolved';

    protected $table = 'sepa_exceptions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'details'     => 'array',
            'open_marker' => 'boolean',
            'resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<SepaPayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(SepaPayment::class, 'sepa_payment_id');
    }
}

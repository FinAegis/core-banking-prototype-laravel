<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A transaction at the Inventi Payment Platform (Finventi) and the SEPA
 * payment it belongs to. The status is Finventi's own, in its API spelling
 * (CREATED, SENT_TO_CLEAR, COMPLETED and so on). It is kept so that the
 * connector knows whether an incoming payment waits for our answer or has
 * already settled, and so that a late notice never moves a status back.
 *
 * @property int $id
 * @property int $finventi_id
 * @property string $direction
 * @property string $type
 * @property string $status
 * @property string|null $sepa_payment_uuid
 * @property Carbon|null $status_changed_at
 * @property Carbon $created_at
 */
class SepaFinventiTransaction extends Model
{
    protected $table = 'sepa_finventi_transactions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'finventi_id'       => 'integer',
            'status_changed_at' => 'datetime',
        ];
    }
}

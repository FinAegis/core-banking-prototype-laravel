<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use App\Domain\Sepa\Finventi\FinventiTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A cancellation request (a SEPA recall) at the Inventi Payment Platform
 * (Finventi) and the SEPA payment it is about. The direction is that of the
 * original payment: OUTBOUND for a recall we asked for, INBOUND for one we
 * received. For a received recall, answer_by is the last day to answer it.
 *
 * Every query sees only the rows of the configured Finventi tenant.
 *
 * @property int $id
 * @property string $tenant_key
 * @property int $cancellation_id
 * @property int $finventi_payment_id
 * @property string $direction
 * @property string|null $scheme
 * @property string|null $reason
 * @property string $status
 * @property string|null $sepa_payment_uuid
 * @property Carbon|null $answer_by
 * @property Carbon|null $status_changed_at
 * @property string|null $actioned_status
 * @property Carbon|null $answered_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class SepaFinventiCancellation extends Model
{
    protected $table = 'sepa_finventi_cancellations';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::addGlobalScope('finventi_tenant', fn (Builder $query) => $query->where('tenant_key', FinventiTenant::key()));
        static::creating(function (self $row): void {
            if (($row->tenant_key ?? '') === '') {
                $row->tenant_key = FinventiTenant::key();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'cancellation_id'     => 'integer',
            'finventi_payment_id' => 'integer',
            'answer_by'           => 'date',
            'status_changed_at'   => 'datetime',
            'answered_at'         => 'datetime',
        ];
    }
}

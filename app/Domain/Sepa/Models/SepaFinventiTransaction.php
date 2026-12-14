<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use App\Domain\Sepa\Finventi\FinventiTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A transaction at the Inventi Payment Platform (Finventi) and the SEPA
 * payment it belongs to. The status is Finventi's own, in its API spelling
 * (CREATED, SENT_TO_CLEAR, COMPLETED and so on). It is kept so that the
 * connector knows whether an incoming payment waits for our answer or has
 * already settled, and so that a late notice never moves a status back.
 *
 * Every query sees only the rows of the configured Finventi tenant, and a
 * new row is written for it (see FinventiTenant).
 *
 * @property int $id
 * @property string $tenant_key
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
            'finventi_id'       => 'integer',
            'status_changed_at' => 'datetime',
        ];
    }
}

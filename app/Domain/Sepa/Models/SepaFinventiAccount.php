<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use App\Domain\Sepa\Finventi\FinventiTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The registration of one of our SEPA IBANs with Finventi's Accounts API.
 * The status is pending (sent, answer unclear: tried again with the same
 * idempotency key), registered, or failed (refused; an operator looks at
 * it).
 *
 * Every query sees only the rows of the configured Finventi tenant.
 *
 * @property int $id
 * @property string $tenant_key
 * @property int $sepa_account_iban_id
 * @property string $iban
 * @property string $idempotency_key
 * @property int|null $finventi_account_id
 * @property string $status
 * @property string|null $last_error
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class SepaFinventiAccount extends Model
{
    public const string PENDING = 'pending';

    public const string REGISTERED = 'registered';

    public const string FAILED = 'failed';

    protected $table = 'sepa_finventi_accounts';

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
            'sepa_account_iban_id' => 'integer',
            'finventi_account_id'  => 'integer',
        ];
    }
}

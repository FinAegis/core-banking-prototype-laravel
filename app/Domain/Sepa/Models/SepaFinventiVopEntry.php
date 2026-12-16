<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use App\Domain\Sepa\Finventi\FinventiTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A SEPA IBAN of ours on Finventi's payee check list (see
 * FinventiVopDirectory). Pending: an add or a name update was sent and its
 * answer is not known yet, so Finventi may or may not have the IBAN, under
 * either name. Listed: Finventi has it with the name whose hash is kept.
 * Failed: Finventi refused it. A refused add keeps the hash of the refused
 * name and is tried again when the name changes or an operator asks. A
 * refused name update keeps no hash, because Finventi still answers with
 * the old name. It is tried again with growing pauses (retry_at); the
 * refused name's hash and the attempts are kept, and after the last attempt
 * an operator gets a case and the name is not sent again until it changes.
 * Removed: taken off because its holder is gone, or with --remove-all.
 *
 * @property int $id
 * @property string $tenant_key
 * @property int $sepa_account_iban_id
 * @property string $iban
 * @property string|null $name_hash
 * @property string $status
 * @property string|null $last_error
 * @property int $update_attempts
 * @property string|null $refused_name_hash
 * @property \Carbon\Carbon|null $retry_at
 */
class SepaFinventiVopEntry extends Model
{
    public const string PENDING = 'pending';

    public const string LISTED = 'listed';

    public const string FAILED = 'failed';

    public const string REMOVED = 'removed';

    protected $table = 'sepa_finventi_vop_entries';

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
            'update_attempts'      => 'integer',
            'retry_at'             => 'datetime',
        ];
    }
}

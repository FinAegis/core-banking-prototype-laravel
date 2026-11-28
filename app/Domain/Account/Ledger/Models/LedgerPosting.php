<?php

declare(strict_types=1);

namespace App\Domain\Account\Ledger\Models;

use App\Domain\Shared\Traits\UsesTenantConnection;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $uuid
 * @property string $reference
 * @property string $kind
 * @property string $fingerprint
 * @property array<int, array<string, mixed>> $legs
 * @property array<string, mixed>|null $metadata
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class LedgerPosting extends Model
{
    use UsesTenantConnection;

    public const UPDATED_AT = null;

    protected $table = 'ledger_postings';

    protected $guarded = ['id'];

    protected $casts = [
        'legs'       => 'array',
        'metadata'   => 'array',
        'created_at' => 'datetime',
    ];
}

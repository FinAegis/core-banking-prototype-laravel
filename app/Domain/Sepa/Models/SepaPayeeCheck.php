<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use App\Domain\Sepa\ValueObjects\Iban;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * One payee name check: who asked, a keyed hash of the IBAN, the path and
 * the answer. It keeps no typed or returned name and no IBAN, and is
 * deleted after 13 months, the time a customer has to claim for a wrongly
 * executed payment (Directive 2015/2366 Art. 71(1)).
 *
 * @property int $id
 * @property int|null $user_id
 * @property string $iban_hash
 * @property string $country
 * @property string $path own, simulated or finventi
 * @property string $result
 * @property string|null $reason
 * @property bool $limited
 * @property \Illuminate\Support\Carbon $created_at
 */
class SepaPayeeCheck extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $table = 'sepa_payee_checks';

    protected $fillable = ['user_id', 'iban_hash', 'country', 'path', 'result', 'reason', 'limited'];

    protected $casts = [
        'limited'    => 'boolean',
        'created_at' => 'datetime',
    ];

    public static function ibanHash(Iban $iban): string
    {
        return hash_hmac('sha256', $iban->value(), (string) config('app.key'));
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subMonths(13));
    }
}

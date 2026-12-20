<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One imported copy of a sanctions list. Screening reads only the active one.
 *
 * @property int $id
 * @property string $source
 * @property string $global_file_id
 * @property Carbon|null $generated_at
 * @property int $entity_count
 * @property int $name_count
 * @property string $status
 * @property Carbon|null $checked_at
 */
class SepaSanctionsList extends Model
{
    public const string SOURCE_EU = 'eu_fsf';

    /** The United Nations Security Council consolidated list. */
    public const string SOURCE_UN = 'un_sc';

    /** The list of the Lithuanian Financial Crime Investigation Service. */
    public const string SOURCE_LT = 'lt_fntt';

    /** OpenSanctions data on the European Union, United Nations and Lithuanian lists. */
    public const string SOURCE_OS = 'opensanctions';

    /** Being written; a row left in this state means the import stopped. */
    public const string IMPORTING = 'importing';

    public const string ACTIVE = 'active';

    public const string SUPERSEDED = 'superseded';

    protected $table = 'sepa_sanctions_lists';

    protected $guarded = ['id'];

    public static function active(string $source): ?self
    {
        return self::query()->where('source', $source)->where('status', self::ACTIVE)->latest('id')->first();
    }

    /** @return HasMany<SepaSanctionsName, $this> */
    public function names(): HasMany
    {
        return $this->hasMany(SepaSanctionsName::class, 'list_id');
    }

    protected function casts(): array
    {
        return [
            'generated_at' => 'datetime',
            'checked_at'   => 'datetime',
            'entity_count' => 'integer',
            'name_count'   => 'integer',
        ];
    }
}

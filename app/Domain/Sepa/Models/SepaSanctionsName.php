<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One published name of a listed subject.
 *
 * @property int $id
 * @property int $list_id
 * @property string $entity_id
 * @property string|null $eu_reference
 * @property string $subject_type
 * @property string $whole_name
 * @property string $normalised
 * @property bool $strong
 * @property string|null $birth_dates SanctionsBirthDates tokens of the subject
 * @property \Illuminate\Support\Carbon|null $amended_on the date of the entry's last amendment
 */
class SepaSanctionsName extends Model
{
    public $timestamps = false;

    protected $table = 'sepa_sanctions_names';

    protected $guarded = ['id'];

    /** @return BelongsTo<SepaSanctionsList, $this> */
    public function list(): BelongsTo
    {
        return $this->belongsTo(SepaSanctionsList::class, 'list_id');
    }

    protected function casts(): array
    {
        return ['strong' => 'boolean', 'amended_on' => 'date'];
    }
}

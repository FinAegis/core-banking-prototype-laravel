<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One run of the customer screening: the daily run or the run after a list
 * import, with the list version and its counts (legal review of 2026-12-18,
 * point S5).
 *
 * @property int $id
 * @property string $trigger
 * @property string|null $list_ref
 * @property int $clear
 * @property int $hit
 * @property int $unavailable
 * @property \Illuminate\Support\Carbon $started_at
 * @property \Illuminate\Support\Carbon|null $finished_at
 */
class SepaScreeningRun extends Model
{
    public $timestamps = false;

    protected $table = 'sepa_screening_runs';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'clear'       => 'integer',
            'hit'         => 'integer',
            'unavailable' => 'integer',
            'started_at'  => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}

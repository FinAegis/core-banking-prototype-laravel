<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The company details of a business customer (one business organisation
 * team), entered and checked by an operator.
 *
 * @property int $id
 * @property int $team_id
 * @property string $legal_name
 * @property string|null $registration_number
 * @property string|null $country
 * @property Carbon|null $checked_at
 * @property int|null $checked_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SepaBusinessProfile extends Model
{
    protected $table = 'sepa_business_profiles';

    protected $guarded = ['id'];

    protected $casts = [
        'checked_at' => 'datetime',
    ];

    /**
     * @return HasMany<SepaBusinessPerson, $this>
     */
    public function persons(): HasMany
    {
        return $this->hasMany(SepaBusinessPerson::class, 'profile_id');
    }
}

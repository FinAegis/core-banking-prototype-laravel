<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A beneficial owner, manager or representative of a business customer.
 * Never deleted: a removed person keeps removed_at and removed_by.
 *
 * @property int $id
 * @property string $uuid
 * @property int $profile_id
 * @property string $role
 * @property string $name
 * @property string|null $birth_date
 * @property string|null $ownership_percent
 * @property string|null $country
 * @property int|null $entered_by
 * @property Carbon|null $removed_at
 * @property int|null $removed_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SepaBusinessPerson extends Model
{
    public const string BENEFICIAL_OWNER = 'beneficial_owner';

    public const string MANAGER = 'manager';

    public const string REPRESENTATIVE = 'representative';

    /** The roles, in words. */
    public const array ROLES = [
        self::BENEFICIAL_OWNER => 'beneficial owner',
        self::MANAGER          => 'manager',
        self::REPRESENTATIVE   => 'representative',
    ];

    protected $table = 'sepa_business_persons';

    protected $guarded = ['id'];

    protected $casts = [
        'ownership_percent' => 'decimal:2',
        'removed_at'        => 'datetime',
    ];

    /** The share of ownership in words, such as "25.5 percent", or null. */
    public function shareInWords(): ?string
    {
        if ($this->ownership_percent === null) {
            return null;
        }

        return rtrim(rtrim((string) $this->ownership_percent, '0'), '.') . ' percent';
    }

    /**
     * @return BelongsTo<SepaBusinessProfile, $this>
     */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(SepaBusinessProfile::class, 'profile_id');
    }
}

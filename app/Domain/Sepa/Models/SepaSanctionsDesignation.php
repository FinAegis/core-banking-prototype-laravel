<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A designation entered by hand from the Official Journal (sanctions step
 * 5a). It is screened like an entry of the European Union list until it is
 * retired.
 *
 * @property int $id
 * @property string $uuid
 * @property string $subject_type
 * @property list<string> $names
 * @property string|null $birth_dates
 * @property string $reference
 * @property string|null $note
 * @property int|null $entered_by
 * @property Carbon|null $customers_checked_at
 * @property Carbon|null $retired_at
 * @property int|null $retired_by
 * @property string|null $retire_note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SepaSanctionsDesignation extends Model
{
    public const string PERSON = 'person';

    public const string ENTERPRISE = 'enterprise';

    /** @var array<string, string> */
    public const array TYPES = [
        self::PERSON     => 'A person',
        self::ENTERPRISE => 'A company or another organisation',
    ];

    protected $table = 'sepa_sanctions_designations';

    protected $guarded = ['id'];

    protected $casts = [
        'names'                => 'array',
        'retired_at'           => 'datetime',
        'customers_checked_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function enterer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function retirer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'retired_by');
    }
}

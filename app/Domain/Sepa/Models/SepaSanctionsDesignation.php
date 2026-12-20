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
 * @property string $source where the designation was published (SOURCES)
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

    public const string OFFICIAL_JOURNAL = 'official_journal';

    public const string NATIONAL_LIST = 'lt_national';

    public const string TERRORISM_LIST = 'fntt_terrorism';

    public const string OTHER_LIST = 'other';

    /**
     * Annex XIX of Council Regulation (EU) No 833/2014: entities that no
     * transaction may run with (Article 5aa). A ban, not an asset freeze
     * (legal review of 2026-12-18, point S3).
     */
    public const string ANNEX_XIX = 'eu_annex_xix';

    /**
     * Where a designation was published. The national list and the
     * terrorism list of the Financial Crime Investigation Service are not
     * published as files, so their people are entered here (legal review of
     * 2026-12-18, point M5).
     *
     * @var array<string, string>
     */
    public const array SOURCES = [
        self::OFFICIAL_JOURNAL => 'Official Journal of the European Union',
        self::NATIONAL_LIST    => 'Lithuanian national sanctions list',
        self::TERRORISM_LIST   => 'terrorism list of the Financial Crime Investigation Service',
        self::OTHER_LIST       => 'another sanctions list',
        self::ANNEX_XIX        => 'transaction ban list in Annex XIX of Council Regulation (EU) No 833/2014',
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

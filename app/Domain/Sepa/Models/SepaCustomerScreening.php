<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * The latest sanctions check of one SEPA customer (CustomerScreening).
 *
 * @property int $id
 * @property int $user_id
 * @property string|null $list_ref
 * @property string $status clear, hit or unavailable
 * @property string|null $entity_key
 * @property string|null $matched_name
 * @property string|null $list_name
 * @property string|null $subject_source identity or display: which name hit
 * @property string|null $subject_key the clearance key of the name that hit
 * @property string|null $entity_fingerprint the version of the list entry that hit (ListEntryFingerprints)
 * @property string|null $subjects_hash the names and birth date screened
 * @property string|null $case_uuid
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $checked_at
 */
class SepaCustomerScreening extends Model
{
    public const string CLEAR = 'clear';

    public const string HIT = 'hit';

    public const string UNAVAILABLE = 'unavailable';

    protected $table = 'sepa_customer_screenings';

    protected $guarded = ['id'];

    protected $casts = [
        'confirmed_at' => 'datetime',
        'checked_at'   => 'datetime',
    ];
}

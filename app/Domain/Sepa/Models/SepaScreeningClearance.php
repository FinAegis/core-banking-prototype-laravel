<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * One cleared match of the allow-list (ScreeningClearances).
 *
 * @property int $id
 * @property string $kind
 * @property string $subject_key
 * @property string $subject_name
 * @property string $entity_key
 * @property string $matched_name
 * @property string $reason
 * @property int|null $cleared_by
 * @property Carbon|null $revoked_at
 * @property string|null $entity_fingerprint
 * @property Carbon|null $review_due_at
 * @property Carbon|null $suspended_at
 * @property string|null $suspension_reason
 * @property Carbon|null $reviewed_at
 * @property int|null $reviewed_by
 * @property int|null $user_id
 * @property Carbon|null $created_at
 */
class SepaScreeningClearance extends Model
{
    protected $table = 'sepa_screening_clearances';

    protected $guarded = ['id'];

    protected $casts = [
        'revoked_at'    => 'datetime',
        'review_due_at' => 'datetime',
        'suspended_at'  => 'datetime',
        'reviewed_at'   => 'datetime',
    ];
}

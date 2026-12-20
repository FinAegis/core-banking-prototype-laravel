<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The country where a SEPA customer lives, and an exemption from the Russia
 * rules (RussiaMeasures). One row per customer.
 *
 * @property int $id
 * @property int $user_id
 * @property string $residence_country
 * @property Carbon $declared_at
 * @property string|null $exemption citizenship or residence_permit
 * @property string|null $exemption_country
 * @property Carbon|null $exemption_until the last day the exemption counts
 * @property int|null $exemption_recorded_by
 * @property Carbon|null $exemption_recorded_at
 * @property string|null $exemption_note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SepaResidenceDeclaration extends Model
{
    protected $table = 'sepa_residence_declarations';

    protected $guarded = ['id'];

    protected $casts = [
        'declared_at'           => 'datetime',
        'exemption_until'       => 'date',
        'exemption_recorded_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'exemption_recorded_by');
    }
}

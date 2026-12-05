<?php

declare(strict_types=1);

namespace App\Domain\AccountProvisioning\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A feature an operator switched on for one user.
 *
 * @property int $id
 * @property int $user_id
 * @property string $feature
 * @property int|null $granted_by
 * @property string|null $note
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class FeatureGrant extends Model
{
    protected $table = 'user_feature_grants';

    protected $fillable = ['user_id', 'feature', 'granted_by', 'note'];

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
    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }
}

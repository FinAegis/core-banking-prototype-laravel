<?php

declare(strict_types=1);

namespace App\Domain\Subscription\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Zelta Pro given by an operator (see ProGifts).
 *
 * @property string $id
 * @property int $user_id
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property int|null $granted_by
 * @property string|null $note
 * @property Carbon|null $revoked_at
 * @property int|null $revoked_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ProGift extends Model
{
    use HasUuids;

    /** @var string */
    protected $table = 'pro_gifts';

    /** @var list<string> */
    protected $fillable = ['user_id', 'starts_at', 'ends_at', 'granted_by', 'note', 'revoked_at', 'revoked_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at'  => 'datetime',
            'ends_at'    => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Gifts that give Pro right now.
     *
     * @param  Builder<ProGift>  $query
     * @return Builder<ProGift>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')
            ->where('starts_at', '<=', now())
            ->where('ends_at', '>', now());
    }
}

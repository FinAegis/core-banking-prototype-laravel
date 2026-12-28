<?php

declare(strict_types=1);

namespace App\Domain\Governance\Models;

use App\Domain\Governance\Contracts\IVotingPowerStrategy;
use App\Domain\Governance\Contracts\VotingPowerStrategy;
use App\Domain\Governance\Enums\PollStatus;
use App\Domain\Governance\Enums\PollType;
use App\Domain\Governance\Services\Cache\PollCacheService;
use App\Domain\Governance\ValueObjects\PollOption;
use App\Domain\Governance\ValueObjects\PollResult;
use App\Domain\Shared\Traits\UsesTenantConnection;
use App\Models\User;
use Database\Factories\PollFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @method static \Illuminate\Database\Eloquent\Builder where(string $column, mixed $operator = null, mixed $value = null, string $boolean = 'and')
 * @method static \Illuminate\Database\Eloquent\Builder whereDate(string $column, mixed $operator, string|\DateTimeInterface|null $value = null)
 * @method static \Illuminate\Database\Eloquent\Builder whereMonth(string $column, mixed $operator, string|\DateTimeInterface|null $value = null)
 * @method static \Illuminate\Database\Eloquent\Builder whereYear(string $column, mixed $value)
 * @method static \Illuminate\Database\Eloquent\Builder whereIn(string $column, mixed $values)
 * @method static static updateOrCreate(array $attributes, array $values = [])
 * @method static static firstOrCreate(array $attributes, array $values = [])
 * @method static static|null find(mixed $id, array $columns = ['*'])
 * @method static static|null first(array $columns = ['*'])
 * @method static \Illuminate\Database\Eloquent\Collection get(array $columns = ['*'])
 * @method static \Illuminate\Support\Collection pluck(string $column, string|null $key = null)
 * @method static int count(string $columns = '*')
 * @method static mixed sum(string $column)
 * @method static \Illuminate\Database\Eloquent\Builder orderBy(string $column, string $direction = 'asc')
 * @method static \Illuminate\Database\Eloquent\Builder latest(string $column = null)
 */
class Poll extends Model
{
    use UsesTenantConnection;
    use HasFactory;

    protected static function newFactory()
    {
        return PollFactory::new();
    }

    protected $fillable = [
        'uuid',
        'title',
        'description',
        'type',
        'options',
        'start_date',
        'end_date',
        'status',
        'required_participation',
        'voting_power_strategy',
        'execution_workflow',
        'created_by',
        'metadata',
    ];

    protected $casts = [
        'uuid'                   => 'string',
        'type'                   => PollType::class,
        'status'                 => PollStatus::class,
        'options'                => 'array',
        'start_date'             => 'datetime',
        'end_date'               => 'datetime',
        'required_participation' => 'integer',
        'metadata'               => 'array',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(
            function ($poll) {
                if (empty($poll->uuid)) {
                    $poll->uuid = (string) Str::uuid();
                }
            }
        );

        // Polls change in the API, in GraphQL and in the admin panel, so the
        // cached copies are cleared here and not in each of them.
        $forget = fn (Poll $poll) => $poll->getConnection()->afterCommit(
            fn () => app(PollCacheService::class)->invalidatePollCache($poll->uuid)
        );
        static::saved($forget);
        static::deleted($forget);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'uuid');
    }

    public function votes(): HasMany
    {
        return $this->hasMany(Vote::class);
    }

    public function getOptionsAsObjects(): array
    {
        return array_map(
            fn (array $option) => new PollOption(
                id: $option['id'],
                label: $option['label'],
                description: $option['description'] ?? null,
                metadata: $option['metadata'] ?? []
            ),
            $this->options ?? []
        );
    }

    public function setOptionsFromObjects(array $options): void
    {
        $this->options = array_map(
            fn (PollOption $option) => $option->toArray(),
            $options
        );
    }

    public function isActive(): bool
    {
        return $this->status === PollStatus::ACTIVE
            && $this->start_date <= now()
            && $this->end_date >= now();
    }

    public function isExpired(): bool
    {
        return $this->end_date < now();
    }

    public function canVote(): bool
    {
        return $this->isActive() && ! $this->isExpired();
    }

    public function getDurationInHours(): int
    {
        return (int) $this->start_date->diffInHours($this->end_date);
    }

    public function getTimeRemainingInHours(): int
    {
        if (! $this->isActive()) {
            return 0;
        }

        return (int) max(0, now()->diffInHours($this->end_date, false));
    }

    public function calculateResults(): PollResult
    {
        $votes = Vote::query()
            ->where('poll_id', $this->id)
            ->get(['id', 'selected_options', 'voting_power'])
            ->map(fn (Vote $vote): array => [
                'selected_options' => $vote->selectedOptionIds(),
                'voting_power'     => $vote->voting_power,
            ])
            ->all();

        return PollResult::calculate(
            pollUuid: $this->uuid,
            votes: $votes,
            options: $this->options ?? [],
            totalEligibleVotingPower: $this->eligibleVotingPower()
        );
    }

    /**
     * The voting power of everyone who can vote. A balance can shrink after
     * its owner voted, so it is never less than the power already cast.
     */
    public function eligibleVotingPower(): int
    {
        /** @var IVotingPowerStrategy|VotingPowerStrategy $strategy */
        $strategy = app($this->voting_power_strategy ?? 'one_user_one_vote');

        return max($strategy->totalPower($this), $this->getTotalVotingPower());
    }

    public function hasUserVoted(string $userUuid): bool
    {
        return $this->votes()
            ->where('user_uuid', $userUuid)
            ->exists();
    }

    public function getUserVote(string $userUuid): ?Vote
    {
        return $this->votes()
            ->where('user_uuid', $userUuid)
            ->first();
    }

    public function getVoteCount(): int
    {
        return $this->votes()->count();
    }

    public function getTotalVotingPower(): int
    {
        return (int) $this->votes()->sum('voting_power');
    }

    public function scopeActive($query)
    {
        return $query->where('status', PollStatus::ACTIVE)
            ->where('start_date', '<=', now())
            ->where('end_date', '>=', now());
    }

    public function scopeByType($query, PollType $type)
    {
        return $query->where('type', $type);
    }

    public function scopeByCreator($query, string $userUuid)
    {
        return $query->where('created_by', $userUuid);
    }

    public function scopeExpired($query)
    {
        return $query->where('end_date', '<', now());
    }

    public function scopeUpcoming($query)
    {
        return $query->where('start_date', '>', now());
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * Get the activity logs for this model.
     */
    /**
     * @return \Illuminate\Database\Eloquent\Relations\MorphMany
     */
    /**
     * @return \Illuminate\Database\Eloquent\Relations\MorphMany
     */
    public function logs()
    {
        return $this->morphMany(\App\Domain\Activity\Models\Activity::class, 'subject');
    }
}

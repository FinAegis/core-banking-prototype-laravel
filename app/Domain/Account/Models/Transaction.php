<?php

namespace App\Domain\Account\Models;

use App\Domain\Account\Events\AssetBalanceAdded;
use App\Domain\Account\Events\AssetBalanceSubtracted;
use App\Domain\Account\Events\MoneyAdded;
use App\Domain\Account\Events\MoneySubtracted;
use App\Domain\Shared\EventSourcing\TenantAwareStoredEvent;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string|null $aggregate_uuid
 * @property int|null $aggregate_version
 * @property int $event_version
 * @property string $event_class
 * @property array $event_properties
 * @property array $meta_data
 * @property Carbon $created_at
 * @property string|null $compliance_status
 * @property string|null $risk_level
 * @property float|null $risk_score
 * @property array|null $patterns_detected
 * @property Carbon|null $flagged_at
 * @property string|null $flagged_by
 * @property string|null $flag_reason
 * @property Carbon|null $cleared_at
 * @property string|null $cleared_by
 * @property string|null $clear_reason
 */
class Transaction extends TenantAwareStoredEvent
{
    use HasFactory;

    public $table = 'transactions';

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    public $casts = [
        'event_properties'  => 'array',
        'meta_data'         => 'array',
        'patterns_detected' => 'array',
        'risk_score'        => 'float',
        'flagged_at'        => 'datetime',
        'cleared_at'        => 'datetime',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'compliance_status',
        'risk_level',
        'risk_score',
        'patterns_detected',
        'flagged_at',
        'flagged_by',
        'flag_reason',
        'cleared_at',
        'cleared_by',
        'clear_reason',
    ];

    /**
     * Create a new factory instance for the model.
     *
     * @return \Database\Factories\TransactionFactory
     */
    protected static function newFactory(): \Database\Factories\TransactionFactory
    {
        return \Database\Factories\TransactionFactory::new();
    }

    /**
     * The amount in the smallest unit of its asset, or null when the event
     * moves no money. The amount is part of the event, not a column.
     */
    public function eventAmount(): ?int
    {
        $amount = $this->event_properties['amount'] ?? null;

        return is_numeric($amount) ? (int) $amount : null;
    }

    /**
     * "deposit" when money came in, "withdrawal" when it went out. A type in
     * the metadata of the event record comes first.
     */
    public function eventType(): string
    {
        $type = $this->meta_data['type'] ?? null;

        if (is_string($type) && $type !== '') {
            return $type;
        }

        return match ($this->event_class) {
            'asset_balance_added', 'money_added', AssetBalanceAdded::class, MoneyAdded::class                     => 'deposit',
            'asset_balance_subtracted', 'money_subtracted', AssetBalanceSubtracted::class, MoneySubtracted::class => 'withdrawal',
            default                                                                                               => 'unknown',
        };
    }

    /**
     * When the event was recorded. The stored event keeps created_at as text.
     */
    public function eventTime(): Carbon
    {
        return Carbon::parse($this->created_at);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'aggregate_uuid', 'uuid');
    }
}

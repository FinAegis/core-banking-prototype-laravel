<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A SEPA decision that waits for, or got, a second approval (legal review of
 * 2026-12-18, point M8). See SepaApprovals.
 *
 * @property int $id
 * @property string $uuid
 * @property string $action
 * @property int|null $sepa_payment_id
 * @property int|null $customer_user_id
 * @property int|null $clearance_id
 * @property string $subject_key
 * @property string $note
 * @property array<string, mixed>|null $context
 * @property int $requested_by
 * @property string $requested_via
 * @property \Illuminate\Support\Carbon|null $confirmed_at
 * @property string $status
 * @property bool|null $pending_marker
 * @property int|null $decided_by
 * @property string|null $decision_note
 * @property string|null $error
 * @property \Illuminate\Support\Carbon|null $decided_at
 * @property \Illuminate\Support\Carbon $created_at
 * @property \Illuminate\Support\Carbon $updated_at
 * @property-read SepaPayment|null $payment
 * @property-read User|null $customer
 * @property-read SepaScreeningClearance|null $clearance
 * @property-read User|null $requester
 * @property-read User|null $decider
 */
class SepaApproval extends Model
{
    public const string PENDING = 'pending';

    public const string EXECUTING = 'executing';

    public const string APPROVED = 'approved';

    public const string REJECTED = 'rejected';

    public const string FAILED = 'failed';

    protected $table = 'sepa_approvals';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'pending_marker' => 'boolean',
            'context'        => 'array',
            'confirmed_at'   => 'datetime',
            'decided_at'     => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<SepaPayment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(SepaPayment::class, 'sepa_payment_id');
    }

    /**
     * @return BelongsTo<SepaScreeningClearance, $this>
     */
    public function clearance(): BelongsTo
    {
        return $this->belongsTo(SepaScreeningClearance::class, 'clearance_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}

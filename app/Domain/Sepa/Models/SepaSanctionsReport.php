<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A task to report a sanctions hold to the authority (legal review of
 * 2026-12-18, point M4). It opens when the hold starts and is due at the end
 * of the second Lithuanian working day after that day.
 *
 * @property int $id
 * @property string $uuid
 * @property string $kind
 * @property int $exception_id
 * @property int|null $sepa_payment_id
 * @property int|null $user_id
 * @property string $status
 * @property Carbon $started_at
 * @property Carbon $due_at
 * @property Carbon $escalate_at
 * @property Carbon|null $escalated_at
 * @property Carbon|null $overdue_at
 * @property list<array{what: string, asset: string, amount: string}>|null $amounts_at_start
 * @property Carbon|null $frozen_at
 * @property list<array{what: string, asset: string, amount: string}>|null $amounts_at_freeze
 * @property Carbon|null $reported_at
 * @property string|null $authority_reference
 * @property string|null $aml_report_reference
 * @property int|null $closed_by
 * @property Carbon|null $closed_at
 * @property string|null $notes
 * @property string|null $page_pending
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SepaSanctionsReport extends Model
{
    public const string KIND_PAYMENT_HOLD = 'payment_hold';

    public const string KIND_CUSTOMER_HIT = 'customer_hit';

    public const string KIND_FROZEN_CREDIT = 'frozen_account_credit';

    /** @var array<string, string> */
    public const array KINDS = [
        self::KIND_PAYMENT_HOLD  => 'Payment held by a hit',
        self::KIND_CUSTOMER_HIT  => 'Customer hit',
        self::KIND_FROZEN_CREDIT => 'Money for a frozen customer',
    ];

    public const string OPEN = 'open';

    public const string REPORTED = 'reported';

    public const string NOT_NEEDED = 'not_needed';

    /** @var array<string, string> */
    public const array STATUSES = [
        self::OPEN       => 'to report',
        self::REPORTED   => 'reported',
        self::NOT_NEEDED => 'no report',
    ];

    protected $table = 'sepa_sanctions_reports';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'started_at'        => 'datetime',
            'due_at'            => 'datetime',
            'escalate_at'       => 'datetime',
            'escalated_at'      => 'datetime',
            'overdue_at'        => 'datetime',
            'amounts_at_start'  => 'array',
            'frozen_at'         => 'datetime',
            'amounts_at_freeze' => 'array',
            'reported_at'       => 'datetime',
            'closed_at'         => 'datetime',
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
     * @return BelongsTo<User, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<SepaException, $this>
     */
    public function exception(): BelongsTo
    {
        return $this->belongsTo(SepaException::class, 'exception_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A customer's request for their sanctions screening records (sanctions
 * step 5b). The data protection officer proposes what the customer may see,
 * and a compliance officer agrees to it.
 *
 * @property int $id
 * @property string $uuid
 * @property int $user_id
 * @property string|null $user_uuid
 * @property Carbon $received_on
 * @property string|null $request_note
 * @property string $status
 * @property int $opened_by
 * @property string|null $outcome
 * @property string|null $proposal_note
 * @property int|null $proposed_by
 * @property Carbon|null $proposed_at
 * @property string|null $records_hash the records the decision was proposed on
 * @property string|null $return_note
 * @property int|null $decided_by
 * @property string|null $decision_note
 * @property Carbon|null $decided_at
 * @property string|null $customer_copy the copy agreed to, encrypted
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SepaAccessRequest extends Model
{
    public const string OPEN = 'open';

    public const string PROPOSED = 'proposed';

    public const string DECIDED = 'decided';

    /** @var array<string, string> */
    public const array STATUSES = [
        self::OPEN     => 'open',
        self::PROPOSED => 'waiting for a compliance officer',
        self::DECIDED  => 'decided',
    ];

    public const string SHOW_ALL = 'show_all';

    public const string SHOW_UNREPORTED = 'show_unreported';

    public const string SHOW_NONE = 'show_none';

    /** @var array<string, string> */
    public const array OUTCOMES = [
        self::SHOW_ALL        => 'Show the customer every record',
        self::SHOW_UNREPORTED => 'Show every record except those tied to a report sent to the Financial Crime Investigation Service',
        self::SHOW_NONE       => 'Show the customer nothing',
    ];

    protected $table = 'sepa_access_requests';

    protected $guarded = ['id'];

    protected $hidden = ['customer_copy'];

    protected $casts = [
        'user_id'       => 'integer',
        'opened_by'     => 'integer',
        'proposed_by'   => 'integer',
        'decided_by'    => 'integer',
        'received_on'   => 'date',
        'proposed_at'   => 'datetime',
        'decided_at'    => 'datetime',
        'customer_copy' => 'encrypted',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}

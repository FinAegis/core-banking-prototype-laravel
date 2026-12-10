<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The check of one statement from the payment system against our payments.
 *
 * @property int $id
 * @property string $statement_message_id
 * @property Carbon $business_date
 * @property int $opening_cents
 * @property int $closing_cents
 * @property int $entries_net_cents
 * @property int $booked_net_cents
 * @property int $entry_count
 * @property int $matched_count
 * @property string $status
 */
class SepaReconciliation extends Model
{
    public const MATCHED = 'matched';

    public const DIFFERENCES = 'differences';

    /** Being checked; a row left in this state means the check stopped. */
    public const PROCESSING = 'processing';

    /** The check stopped halfway; a statement_incomplete case was opened. */
    public const INCOMPLETE = 'incomplete';

    protected $table = 'sepa_reconciliations';

    protected $guarded = ['id'];

    /** @return HasMany<SepaStatementEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(SepaStatementEntry::class, 'sepa_reconciliation_id');
    }

    protected function casts(): array
    {
        return [
            'business_date'     => 'date',
            'opening_cents'     => 'integer',
            'closing_cents'     => 'integer',
            'entries_net_cents' => 'integer',
            'booked_net_cents'  => 'integer',
            'entry_count'       => 'integer',
            'matched_count'     => 'integer',
        ];
    }
}

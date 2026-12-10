<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a statement and what it matched.
 *
 * @property int $id
 * @property int $sepa_reconciliation_id
 * @property string|null $end_to_end_id
 * @property string $kind payment_out, payment_in, return_in or return_out
 * @property int $amount_cents
 * @property int|null $sepa_payment_id
 * @property string $outcome matched, unmatched, amount_mismatch or conflict
 */
class SepaStatementEntry extends Model
{
    protected $table = 'sepa_statement_entries';

    protected $guarded = ['id'];

    /** @return BelongsTo<SepaPayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(SepaPayment::class, 'sepa_payment_id');
    }

    protected function casts(): array
    {
        return ['amount_cents' => 'integer'];
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use App\Domain\Sepa\Models\SepaFinventiTransaction;
use Illuminate\Support\Facades\DB;

/**
 * The one place that writes a Finventi transaction into
 * sepa_finventi_transactions. The credit transfer sync and the other rails
 * (direct debit, SWIFT, T2) both record through it, so the tenant key, the
 * status order and the insert-then-lock rule can never drift apart.
 */
final class FinventiTransactionRecords
{
    /**
     * Remember the transaction and its latest status. A status is replaced
     * only by a later one, and a final status never changes.
     *
     * A transaction seen for the first time is inserted with an insert that
     * ignores a duplicate key, and only then is the existing row locked. On
     * MySQL, locking a row that does not exist yet takes a gap lock, and two
     * notices for the same new transaction would then deadlock on their
     * inserts. Here the second notice finds the row and waits for the lock.
     *
     * The insert bypasses Eloquent, so the tenant key is written here
     * explicitly; every read goes through the model's tenant scope.
     *
     * @return array{0: SepaFinventiTransaction, 1: string|null} the row, and the status known before this notice (null when new)
     */
    public static function record(FinventiNotice $notice, ?string $paymentUuid = null): array
    {
        $now = now();
        $inserted = SepaFinventiTransaction::query()->insertOrIgnore([
            'tenant_key'        => FinventiTenant::key(),
            'finventi_id'       => $notice->id,
            'direction'         => mb_substr($notice->direction, 0, 10),
            'type'              => mb_substr($notice->type, 0, 30),
            'status'            => mb_substr($notice->status, 0, 30),
            'sepa_payment_uuid' => $paymentUuid,
            'status_changed_at' => $now,
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);

        if ($inserted === 1) {
            return [SepaFinventiTransaction::query()->where('finventi_id', $notice->id)->firstOrFail(), null];
        }

        return DB::transaction(function () use ($notice, $paymentUuid): array {
            $row = SepaFinventiTransaction::query()->where('finventi_id', $notice->id)->lockForUpdate()->firstOrFail();
            $previous = $row->status;

            $changes = [];
            if (! FinventiNotice::isFinalStatus($row->status) && FinventiNotice::rank($notice->status) > FinventiNotice::rank($row->status)) {
                $changes = ['status' => mb_substr($notice->status, 0, 30), 'status_changed_at' => now()];
            }
            if ($paymentUuid !== null && $row->sepa_payment_uuid === null) {
                $changes['sepa_payment_uuid'] = $paymentUuid;
            }
            if ($changes !== []) {
                $row->update($changes);
            }

            return [$row, $previous];
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi\Rails;

use App\Domain\Sepa\Finventi\FinventiNotice;
use App\Domain\Sepa\Models\SepaFinventiTransaction;
use App\Domain\Sepa\Models\SepaPayment;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Remembers the Finventi transactions of the other rails in
 * sepa_finventi_transactions, exactly as FinventiStatusSync does for credit
 * transfers: one row per Finventi id, its latest status, and the payment it
 * belongs to. A status is replaced only by a later one, and a final status
 * never changes. It also reads a payment's details from Finventi.
 */
final class FinventiRailTransactions
{
    public function __construct(private readonly FinventiRailClient $client)
    {
    }

    /**
     * Record the notice and return the row and the status known before it
     * (null when the transaction is new). The row is inserted first and only
     * then locked, so two notices for a new transaction never deadlock on a
     * gap lock.
     *
     * @return array{0: SepaFinventiTransaction, 1: string|null}
     */
    public function record(FinventiNotice $notice, ?string $paymentUuid = null): array
    {
        $now = now();
        $inserted = SepaFinventiTransaction::query()->insertOrIgnore([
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

    /**
     * The payment of ours that a Finventi transaction belongs to.
     */
    public function payment(int $finventiId): ?SepaPayment
    {
        $uuid = SepaFinventiTransaction::query()->where('finventi_id', $finventiId)->value('sepa_payment_uuid');

        return is_string($uuid) ? SepaPayment::query()->where('uuid', $uuid)->first() : null;
    }

    /**
     * The newest Finventi transaction recorded for one of our payments.
     */
    public function latestFor(SepaPayment $payment): ?SepaFinventiTransaction
    {
        return SepaFinventiTransaction::query()->where('sepa_payment_uuid', $payment->uuid)->where('type', 'PAYMENT')->orderByDesc('id')->first();
    }

    /**
     * GET /v3/payments/{id}.
     *
     * @return array<mixed>
     */
    public function details(int $id): array
    {
        $response = $this->client->getPayment($id);
        $details = $response->json();
        if (! $response->successful() || ! is_array($details)) {
            throw new RuntimeException("Finventi payment {$id} could not be read (HTTP {$response->status()}).");
        }

        return $details;
    }

    /**
     * A four-letter reason code from Finventi's details: the status reason,
     * or the reason the other bank gave.
     *
     * @param array<mixed> $details
     */
    public static function reasonCode(array $details): ?string
    {
        foreach ([$details['originReasonCode'] ?? null, $details['statusReason']['code'] ?? null] as $value) {
            if (is_string($value) && preg_match('/^[A-Z0-9]{4}$/', trim($value)) === 1) {
                return trim($value);
            }
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Support;

use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Models\SepaPayment;

/**
 * The one public shape of a SEPA payment: the API, the state-change
 * broadcast and the GDPR export all use it. Metadata and the idempotency
 * key never leave the server.
 */
final class SepaPaymentPresenter
{
    /**
     * The status a customer or app sees. A payment we handed over that the
     * payment system still holds for a second signature has not been sent,
     * so it shows as pending, never as submitted.
     */
    public static function publicStatus(SepaPayment $payment): string
    {
        if ($payment->status === SepaPaymentStatus::Submitted && ($payment->metadata['awaiting_signature'] ?? null) === true) {
            return SepaPaymentStatus::Pending->value;
        }

        return $payment->status->value;
    }

    /** @return array<string, string|null> */
    public static function toArray(SepaPayment $payment): array
    {
        return [
            'id'              => $payment->uuid,
            'direction'       => $payment->direction->value,
            'scheme'          => $payment->scheme->value,
            'status'          => self::publicStatus($payment),
            'amount'          => bcdiv((string) $payment->amount_cents, '100', 2),
            'currency'        => $payment->currency,
            'creditor_name'   => $payment->creditor_name,
            'creditor_iban'   => $payment->creditor_iban,
            'debtor_name'     => $payment->debtor_name,
            'debtor_iban'     => $payment->debtor_iban,
            'remittance_info' => $payment->remittance_info,
            'reason_code'     => $payment->reason_code,
            'created_at'      => $payment->created_at->toIso8601String(),
        ];
    }
}

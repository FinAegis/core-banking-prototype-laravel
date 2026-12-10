<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Support;

use App\Domain\Sepa\Models\SepaPayment;

/**
 * The one public shape of a SEPA payment: the API, the state-change
 * broadcast and the GDPR export all use it. Metadata and the idempotency
 * key never leave the server.
 */
final class SepaPaymentPresenter
{
    /** @return array<string, string|null> */
    public static function toArray(SepaPayment $payment): array
    {
        return [
            'id'              => $payment->uuid,
            'direction'       => $payment->direction->value,
            'scheme'          => $payment->scheme->value,
            'status'          => $payment->status->value,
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

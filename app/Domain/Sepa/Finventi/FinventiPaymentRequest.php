<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use App\Domain\ISO20022\ValueObjects\Pacs008;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\TransportException;
use App\Domain\Sepa\Models\SepaPayment;

/**
 * Builds the body of POST /v3/payments/sepa from the credit transfer we
 * would have sent to CENTROlink (our pacs.008) or from the stored payment.
 * Finventi builds the ISO 20022 message itself. Amounts go in cents, names
 * are cut to the 70 characters Finventi accepts, and the remittance text to
 * 140.
 */
final class FinventiPaymentRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function fromPacs008(Pacs008 $message): array
    {
        $amount = trim($message->amount);
        if (preg_match('/^\d{1,9}(\.\d{1,2})?$/', $amount) !== 1 || ! is_numeric($amount) || $message->currency !== 'EUR') {
            throw TransportException::notSentBecause('The transfer has no euro amount that Finventi can take.');
        }

        return self::body(
            (int) bcmul($amount, '100', 0),
            $message->localInstrument === 'INST',
            $message->endToEndId,
            $message->debtorName,
            $message->debtorIban,
            $message->creditorName,
            $message->creditorIban,
            $message->instructedAgentBic,
            $message->remittanceInfo,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function fromPayment(SepaPayment $payment): array
    {
        return self::body(
            $payment->amount_cents,
            $payment->scheme === SepaScheme::SctInst,
            $payment->end_to_end_id,
            $payment->debtor_name,
            $payment->debtor_iban,
            $payment->creditor_name,
            $payment->creditor_iban,
            $payment->creditor_bic,
            $payment->remittance_info,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function body(int $cents, bool $instant, string $endToEndId, string $debtorName, string $debtorIban, string $creditorName, string $creditorIban, ?string $creditorBic, ?string $remittance): array
    {
        if ($cents <= 0) {
            throw TransportException::notSentBecause('The transfer has no positive amount.');
        }

        $creditor = ['name' => self::name($creditorName), 'account' => ['iban' => $creditorIban]];
        $bic = strtoupper(trim((string) $creditorBic));
        if ($bic !== '' && $bic !== 'NOTPROVIDED') {
            $creditor['agent'] = ['bic' => $bic];
        }

        $body = [
            'amount'       => $cents,
            'currencyCode' => 'EUR',
            'instant'      => $instant,
            'endToEndId'   => mb_substr($endToEndId, 0, 35),
            'debtor'       => ['name' => self::name($debtorName), 'account' => ['iban' => $debtorIban]],
            'creditor'     => $creditor,
        ];

        $remittance = trim((string) $remittance);
        if ($remittance !== '') {
            $body['purpose'] = mb_substr($remittance, 0, 140);
        }

        return $body;
    }

    private static function name(string $name): string
    {
        $name = trim($name);

        return mb_substr($name !== '' ? $name : 'NOTPROVIDED', 0, 70);
    }
}

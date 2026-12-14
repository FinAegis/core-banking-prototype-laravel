<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi\Rails;

/**
 * A SWIFT transfer a customer asks to send. The amount is a decimal string in
 * the currency, for example "1250.50". The payee's account is an IBAN, or
 * another account number together with the BIC of the payee's bank. The
 * country is a two-letter ISO code.
 */
final readonly class SwiftTransfer
{
    public function __construct(
        public string $accountUuid,
        public string $currency,
        public string $amount,
        public string $creditorName,
        public string $creditorAccount,
        public ?string $creditorBic,
        public string $creditorCountry,
        public string $creditorTown,
        public ?string $remittanceInfo,
        public string $idempotencyKey,
    ) {
    }
}

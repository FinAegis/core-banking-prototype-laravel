<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

/**
 * The other party of a payment, as it is screened: the creditor of an
 * outgoing payment, the debtor of an incoming one.
 */
final readonly class ScreeningSubject
{
    public function __construct(
        public string $direction,
        public string $name,
        public string $iban,
        public int $amountCents,
        public ?string $remittanceInfo,
    ) {
    }
}

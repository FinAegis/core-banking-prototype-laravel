<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

/**
 * Who is screened: the other party of a payment (the creditor of an outgoing
 * payment, the debtor of an incoming one), or one of our own customers
 * (direction "customer", no IBAN).
 *
 * birthDate (Y-m-d) lets a listed person with other birth dates pass.
 * clearedKeys are the entity keys an operator cleared for this subject
 * (ScreeningClearances); a match on one of them is skipped. bic and country
 * name the other party's bank when we know them (CounterpartyCountry).
 */
final readonly class ScreeningSubject
{
    public function __construct(
        public string $direction,
        public string $name,
        public string $iban,
        public int $amountCents,
        public ?string $remittanceInfo,
        public ?string $birthDate = null,
        /** @var list<string> */
        public array $clearedKeys = [],
        public ?string $bic = null,
        public ?string $country = null,
    ) {
    }
}

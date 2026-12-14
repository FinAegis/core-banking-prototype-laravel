<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi\Rails;

/**
 * A SEPA Direct Debit collection a customer asks to make: money taken from
 * the debtor's account at another bank under a mandate the customer holds.
 * The amount is a decimal string in euro, for example "49.99". Dates are
 * written as YYYY-MM-DD. Without a settlement date the collection settles on
 * the earliest possible TARGET business day.
 */
final readonly class DirectDebitCollection
{
    public function __construct(
        public string $accountUuid,
        public string $creditorId,
        public string $debtorName,
        public string $debtorIban,
        public string $amount,
        public string $mandateId,
        public string $mandateSignedOn,
        public string $sequenceType,
        public ?string $settlementDate,
        public ?string $remittanceInfo,
        public string $idempotencyKey,
    ) {
    }
}

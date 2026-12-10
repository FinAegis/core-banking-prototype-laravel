<?php

declare(strict_types=1);

namespace App\Domain\Sepa\DataObjects;

use App\Domain\Sepa\Enums\SepaScheme;

/**
 * A credit transfer a customer asks to send. The amount is a decimal string
 * in euro, for example "25.00".
 */
final readonly class OutgoingPayment
{
    public function __construct(
        public string $accountUuid,
        public string $creditorName,
        public string $creditorIban,
        public ?string $creditorBic,
        public string $amount,
        public ?string $remittanceInfo,
        public string $idempotencyKey,
        public SepaScheme $scheme = SepaScheme::Sct,
        public bool $payeeCheckAccepted = false,
    ) {
    }
}

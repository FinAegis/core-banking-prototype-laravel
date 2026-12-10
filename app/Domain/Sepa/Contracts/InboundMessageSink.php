<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Contracts;

/**
 * Takes one ISO 20022 message that arrived from the payment system.
 */
interface InboundMessageSink
{
    public function handle(string $xml): void;
}

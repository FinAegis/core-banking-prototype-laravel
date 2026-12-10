<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Contracts;

use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\TransportException;

/**
 * The connection to the payment system (CENTROlink). Messages from the system
 * come back through InboundMessageSink.
 */
interface SepaTransport
{
    /**
     * Hand one ISO 20022 message to the system.
     *
     * @throws TransportException when it could not be handed over; notSent()
     *                            says whether it surely never left
     */
    public function submit(string $xml, SepaScheme $scheme): void;
}

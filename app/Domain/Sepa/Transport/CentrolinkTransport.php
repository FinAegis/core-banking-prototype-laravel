<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Transport;

use App\Domain\Sepa\Contracts\SepaTransport;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\TransportException;

/**
 * The place for a participant's own CENTROlink connection. The connection
 * channel and its certificates come from the Bank of Lithuania when a
 * participant joins, so FinAegis cannot ship them. Until a participant fills
 * this in, every message is refused before it leaves.
 */
final class CentrolinkTransport implements SepaTransport
{
    public function submit(string $xml, SepaScheme $scheme): void
    {
        throw TransportException::notSentBecause('The CENTROlink connection is not configured. A participant must add its own connection here.');
    }
}

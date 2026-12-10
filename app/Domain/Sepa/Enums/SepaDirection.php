<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Enums;

enum SepaDirection: string
{
    case Outgoing = 'outgoing';
    case Incoming = 'incoming';
}

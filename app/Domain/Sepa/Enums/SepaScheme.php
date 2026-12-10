<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Enums;

/**
 * The European Payments Council scheme a payment runs under: the ordinary
 * credit transfer (settled in cycles) or the instant one.
 */
enum SepaScheme: string
{
    case Sct = 'sct';
    case SctInst = 'sct_inst';
}

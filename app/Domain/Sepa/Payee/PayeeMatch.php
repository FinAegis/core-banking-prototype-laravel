<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Payee;

/**
 * The answer of a payee name check (Verification of Payee).
 */
enum PayeeMatch: string
{
    case Match = 'match';
    case CloseMatch = 'close_match';
    case NoMatch = 'no_match';
    case NotPossible = 'not_possible';
}

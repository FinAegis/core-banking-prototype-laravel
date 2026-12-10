<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Contracts;

use App\Domain\Sepa\Screening\ScreeningResult;
use App\Domain\Sepa\Screening\ScreeningSubject;

/**
 * Sanctions and anti-money-laundering screening of the other party of a SEPA
 * payment. A real provider (a list service or a commercial screening API)
 * implements this; the built-in one is a simulated list for the demo.
 *
 * Callers go through ScreeningGate, which turns an error or a slow answer
 * into "unavailable", so no payment moves without an answer.
 */
interface SepaScreening
{
    public function screen(ScreeningSubject $subject): ScreeningResult;
}

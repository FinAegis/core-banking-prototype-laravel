<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Contracts;

use App\Domain\Sepa\Payee\PayeeCheck;
use App\Domain\Sepa\ValueObjects\Iban;

/**
 * Verification of Payee: asks the payee's bank whether the name belongs to
 * the IBAN. A real participant connects to the scheme's name-check service;
 * the built-in one is simulated. Callers go through PayeeCheckGate, which
 * turns an error into "not possible".
 */
interface PayeeVerifier
{
    public function verify(Iban $iban, string $name): PayeeCheck;
}

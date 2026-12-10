<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Payee;

use App\Domain\Sepa\Contracts\PayeeVerifier;
use App\Domain\Sepa\ValueObjects\Iban;

/**
 * The demo name check. Our own IBANs are answered by our directory. For any
 * other IBAN the name decides, so a demo can show every answer:
 * "VOP NO MATCH", "VOP CLOSE ..." (suggests Hans Muster), "VOP UNAVAILABLE";
 * any other name matches. ops:verify-env fails it in production.
 */
final class SimulatedPayeeVerifier implements PayeeVerifier
{
    public function __construct(private readonly PayeeDirectory $directory)
    {
    }

    public function verify(Iban $iban, string $name): PayeeCheck
    {
        $bankCode = (string) config('sepa.bank_code', '');
        if ($bankCode !== '' && $iban->country() === 'LT' && substr($iban->value(), 4, 5) === $bankCode) {
            return $this->directory->answer($iban, $name);
        }

        $upper = strtoupper(trim($name));

        return match (true) {
            $upper === 'VOP NO MATCH'            => new PayeeCheck(PayeeMatch::NoMatch),
            str_starts_with($upper, 'VOP CLOSE') => new PayeeCheck(PayeeMatch::CloseMatch, 'Hans Muster'),
            $upper === 'VOP UNAVAILABLE'         => new PayeeCheck(PayeeMatch::NotPossible),
            default                              => new PayeeCheck(PayeeMatch::Match),
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use App\Domain\Sepa\Contracts\PayeeVerifier;
use App\Domain\Sepa\Payee\PayeeCheck;
use App\Domain\Sepa\Payee\PayeeMatch;
use App\Domain\Sepa\ValueObjects\Iban;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Verification of Payee through Finventi: asks whether the name belongs to
 * the IBAN before a payment is sent. A close match comes with the name the
 * payee's bank holds, which the payer sees before deciding. Any error is
 * thrown, and PayeeCheckGate turns it into "not possible".
 */
final class FinventiPayeeVerifier implements PayeeVerifier
{
    public function __construct(private readonly FinventiClient $client)
    {
    }

    public function verify(Iban $iban, string $name): PayeeCheck
    {
        $response = $this->client->verifyPayee($iban->value(), $name, (string) Str::uuid());
        if (! $response->successful()) {
            throw new RuntimeException("The Finventi payee check answered HTTP {$response->status()}.");
        }

        $realName = $response->json('realName');

        return match ($response->json('matchResult')) {
            'MATCH'         => new PayeeCheck(PayeeMatch::Match),
            'CLOSE_MATCH'   => new PayeeCheck(PayeeMatch::CloseMatch, is_string($realName) && trim($realName) !== '' ? mb_substr(trim($realName), 0, 140) : null),
            'NO_MATCH'      => new PayeeCheck(PayeeMatch::NoMatch),
            'CANNOT_VERIFY' => new PayeeCheck(PayeeMatch::NotPossible),
            default         => throw new RuntimeException('The Finventi payee check gave an answer we do not know.'),
        };
    }
}

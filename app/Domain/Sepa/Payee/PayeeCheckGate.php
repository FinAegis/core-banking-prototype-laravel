<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Payee;

use App\Domain\Sepa\Contracts\PayeeVerifier;
use App\Domain\Sepa\ValueObjects\Iban;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks the bound name check. An error is "not possible", which the payer
 * may still confirm: the name check never blocks a payment by itself.
 */
final class PayeeCheckGate
{
    public function __construct(private readonly Container $container)
    {
    }

    public function check(Iban $iban, string $name): PayeeCheck
    {
        try {
            return $this->container->make(PayeeVerifier::class)->verify($iban, $name);
        } catch (Throwable $e) {
            Log::warning('SEPA: the payee name check failed.', ['error' => mb_substr($e->getMessage(), 0, 300)]);

            return new PayeeCheck(PayeeMatch::NotPossible);
        }
    }
}

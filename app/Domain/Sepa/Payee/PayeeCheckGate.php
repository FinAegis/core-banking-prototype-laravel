<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Payee;

use App\Domain\Sepa\Contracts\PayeeVerifier;
use App\Domain\Sepa\Exceptions\PayeeCheckLimitReached;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Asks the bound name check. An error is "not possible", which the payer
 * may still confirm: the name check never blocks a payment by itself.
 *
 * Every check that reaches the provider counts against one limit per
 * customer, whichever way it came: the name check API, the wallet page, a
 * payment through the SEPA API, payment rails or GraphQL. A refused payment
 * shows the name too, so without one shared limit anyone could read the
 * names behind IBANs in bulk through payments. Past the limit the provider
 * is not asked and PayeeCheckLimitReached answers 429.
 */
final class PayeeCheckGate
{
    /** Name checks per customer and minute, on every path together. */
    public const int CHECKS_PER_MINUTE = 30;

    private const int WINDOW_SECONDS = 60;

    public function __construct(private readonly Container $container)
    {
    }

    public function check(User $user, Iban $iban, string $name): PayeeCheck
    {
        $key = self::limitKey($user);
        // Counted first, with an atomic increment, so that checks at the
        // same moment cannot all pass the limit together.
        if (RateLimiter::hit($key, self::WINDOW_SECONDS) > self::CHECKS_PER_MINUTE) {
            throw new PayeeCheckLimitReached(max(1, RateLimiter::availableIn($key)), self::CHECKS_PER_MINUTE);
        }

        try {
            return $this->container->make(PayeeVerifier::class)->verify($iban, $name);
        } catch (Throwable $e) {
            Log::warning('SEPA: the payee name check failed.', ['error' => mb_substr($e->getMessage(), 0, 300)]);

            return new PayeeCheck(PayeeMatch::NotPossible);
        }
    }

    public static function limitKey(User $user): string
    {
        return 'sepa-payee-check:user:' . $user->getKey();
    }
}

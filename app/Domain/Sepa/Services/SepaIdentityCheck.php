<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Screening\VerifiedIdentities;
use App\Models\User;

/**
 * SEPA is open only to customers with a completed identity check, so that
 * screening sees their verified name and birth date (legal review of
 * 2026-12-18). The demo is exempt. sepa.identity_check_required switches the
 * requirement off; it stays on in production.
 */
final class SepaIdentityCheck
{
    public const string ERROR_CODE = 'ERR_SEPA_015';

    public function __construct(private readonly VerifiedIdentities $identities)
    {
    }

    public function passed(User $user): bool
    {
        if ((bool) config('demo.mode', false) || ! (bool) config('sepa.identity_check_required', true)) {
            return true;
        }

        // The user's identity status decides too: an expired or withdrawn
        // approval closes SEPA, even with an older completed check on file.
        return $user->hasCompletedKyc() && $this->identities->forUser($user) !== null;
    }

    /**
     * The name a payment gives for this customer: the verified first and
     * last name, or the display name when there is no identity check (the
     * demo). It is the name our payee check answers with, too.
     */
    public function holderName(User $user): string
    {
        return mb_substr($this->identities->forUser($user)?->holderName() ?? trim((string) $user->name), 0, 140);
    }

    public function assertPassed(User $user): void
    {
        if (! $this->passed($user)) {
            throw new SepaPaymentRefused(self::ERROR_CODE);
        }
    }
}

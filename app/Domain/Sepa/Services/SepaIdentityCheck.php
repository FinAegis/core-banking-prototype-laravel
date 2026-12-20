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

    /** A business whose details an operator has not checked yet. */
    public const string BUSINESS_ERROR_CODE = 'ERR_SEPA_016';

    public function __construct(
        private readonly VerifiedIdentities $identities,
        private readonly RussiaMeasures $russia,
    ) {
    }

    /**
     * Whether SEPA needs an identity check here: not in the demo, and not
     * with SEPA_REQUIRE_IDENTITY_CHECK=false.
     */
    public function required(): bool
    {
        return ! (bool) config('demo.mode', false) && (bool) config('sepa.identity_check_required', true);
    }

    public function passed(User $user): bool
    {
        return $this->refusal($user) === null;
    }

    /**
     * Why SEPA is closed to this user, as an error code, or null when it is
     * open: ERR_SEPA_015 without a completed identity check, ERR_SEPA_016
     * for a business whose details an operator has not checked yet (legal
     * review of 2026-12-18, point M5), ERR_SEPA_017 until the customer has
     * stated where they live, and ERR_SEPA_018 where the Russia rules close
     * it (point S3, RussiaMeasures).
     */
    public function refusal(User $user): ?string
    {
        if (! $this->required()) {
            return null;
        }

        // The user's identity status decides too: an expired or withdrawn
        // approval closes SEPA, even with an older completed check on file.
        if (! $user->hasCompletedKyc() || $this->identities->forUser($user) === null) {
            return self::ERROR_CODE;
        }

        if (! $this->businessReady($user)) {
            return self::BUSINESS_ERROR_CODE;
        }

        return $this->russia->refusal($user);
    }

    /**
     * Whether every business this user acts for has details that an
     * operator checked, with a beneficial owner or a manager in force.
     */
    public function businessReady(User $user): bool
    {
        return ! $this->required() || SepaBusinessCustomers::readyFor($user);
    }

    /**
     * The name a payment gives for this customer: the verified first and
     * last name, or the display name when there is no identity check (the
     * demo). It is the name our payee check answers with, too. A payment
     * checks passed() first, so the display name is never used where an
     * identity check is required.
     */
    public function holderName(User $user): string
    {
        return $this->verifiedName($user) ?? mb_substr(trim((string) $user->name), 0, 140);
    }

    /**
     * The verified name, or the display name where no identity check is
     * required; null where one is required and none is on file.
     */
    public function verifiedName(User $user): ?string
    {
        $identity = $this->identities->forUser($user);
        $name = $identity !== null ? trim($identity->holderName()) : ($this->required() ? '' : trim((string) $user->name));

        return $name === '' ? null : mb_substr($name, 0, 140);
    }

    public function assertPassed(User $user): void
    {
        $refusal = $this->refusal($user);
        if ($refusal !== null) {
            throw new SepaPaymentRefused($refusal);
        }
    }
}

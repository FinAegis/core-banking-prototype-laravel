<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Payee;

use App\Domain\Sepa\Screening\VerifiedIdentities;
use App\Domain\Sepa\Screening\VerifiedIdentity;
use App\Models\User;

/**
 * The name an account is held in, as the customer's latest completed
 * identity check read it from their document. A payee name check shows
 * this name, never the display name the customer chose.
 */
final class VerifiedHolderNames
{
    public function __construct(private readonly VerifiedIdentities $identities)
    {
    }

    public function forUser(User $user): ?string
    {
        return $this->forUsers([$user])[(string) $user->uuid] ?? null;
    }

    /**
     * @param  iterable<User>  $users
     * @return array<string, string> the verified name by user uuid; a user
     *                               without a completed identity check is left out
     */
    public function forUsers(iterable $users): array
    {
        return array_map(static fn (VerifiedIdentity $identity): string => $identity->holderName(), $this->identities->forUsers($users));
    }
}

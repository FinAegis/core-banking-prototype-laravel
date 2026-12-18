<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Payee;

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;

/**
 * Answers name checks for our own IBANs. It tells nothing about the account
 * beyond the answer. A close match returns the holder's verified legal name,
 * as the law requires, so the payer can correct it; a match or no match
 * returns no name. An IBAN we do not hold, or a holder without a completed
 * identity check, is "not possible", never an error. A sanctions hold or
 * freeze never changes the answer.
 *
 * On the demo a name is shown only for a seeded demo persona or for the
 * person asking; any other account is "not possible".
 */
final class PayeeDirectory
{
    /** GdprService gives an erased account this email ending. */
    private const string ERASED_EMAIL_SUFFIX = '@anonymized.local';

    public function __construct(
        private readonly IbanAllocator $ibans,
        private readonly PayeeNameMatcher $matcher,
        private readonly VerifiedHolderNames $verifiedNames,
    ) {
    }

    public function answer(Iban $iban, string $name, ?User $requester = null): PayeeCheck
    {
        $account = $this->ibans->accountFor($iban);
        $holder = $account instanceof Account
            ? User::query()->where('uuid', $account->user_uuid)->first()
            : null;

        // A holder who deleted their account is answered like a closed one:
        // the name kept for the anti-money-laundering period is not shown.
        $erased = $holder instanceof User && str_ends_with(mb_strtolower((string) $holder->email), self::ERASED_EMAIL_SUFFIX);
        $holderName = $holder instanceof User && ! $erased ? $this->holderName($holder, $requester) : null;
        if ($holderName === null) {
            return new PayeeCheck(PayeeMatch::NotPossible);
        }

        $person = ! (bool) config('demo.mode', false);
        $result = $this->matcher->compare($holderName, $name, $person);

        return new PayeeCheck($result, $result === PayeeMatch::CloseMatch ? $holderName : null);
    }

    private function holderName(User $holder, ?User $requester): ?string
    {
        if (! (bool) config('demo.mode', false)) {
            return $this->verifiedNames->forUser($holder);
        }

        $own = $requester instanceof User && $requester->is($holder);
        if (! $own && ! self::isDemoPersona($holder)) {
            return null;
        }

        $name = trim((string) $holder->name);

        return $name === '' ? null : $name;
    }

    private static function isDemoPersona(User $user): bool
    {
        $email = mb_strtolower((string) $user->email);
        /** @var list<string> $domains */
        $domains = (array) config('sepa.vop.demo_persona_domains', []);

        foreach ($domains as $domain) {
            if ($domain !== '' && str_ends_with($email, '@' . mb_strtolower($domain))) {
                return true;
            }
        }

        return false;
    }
}

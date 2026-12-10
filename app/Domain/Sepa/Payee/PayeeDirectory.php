<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Payee;

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;

/**
 * Answers name checks for our own IBANs, from other banks or our own
 * customers. It tells nothing about the account beyond the answer: a close
 * match returns the holder's name so the payer can correct it, and an IBAN
 * we do not hold is "not possible", never an error.
 */
final class PayeeDirectory
{
    public function __construct(
        private readonly IbanAllocator $ibans,
        private readonly PayeeNameMatcher $matcher,
    ) {
    }

    public function answer(Iban $iban, string $name): PayeeCheck
    {
        $account = $this->ibans->accountFor($iban);
        $holder = $account instanceof Account
            ? User::query()->where('uuid', $account->user_uuid)->value('name')
            : null;

        if (! is_string($holder) || trim($holder) === '') {
            return new PayeeCheck(PayeeMatch::NotPossible);
        }

        $result = $this->matcher->compare($holder, $name);

        return new PayeeCheck($result, $result === PayeeMatch::CloseMatch ? $holder : null);
    }
}

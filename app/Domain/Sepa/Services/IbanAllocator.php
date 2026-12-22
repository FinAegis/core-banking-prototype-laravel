<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Models\SepaAccountIban;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Infrastructure\Database\Savepoint;
use Illuminate\Database\UniqueConstraintViolationException;
use RuntimeException;

/**
 * Gives each FinAegis account its own Lithuanian IBAN under the participant's
 * bank code (sepa.bank_code) with a random account number, and finds the
 * account of an incoming IBAN.
 */
final class IbanAllocator
{
    private const int ATTEMPTS = 10;

    public function forAccount(Account $account): Iban
    {
        $row = SepaAccountIban::query()->where('account_uuid', $account->uuid)->first();

        if (! $row instanceof SepaAccountIban) {
            try {
                $row = Savepoint::forModel(SepaAccountIban::class, fn () => SepaAccountIban::query()->create(['account_uuid' => $account->uuid]));
            } catch (UniqueConstraintViolationException) {
                $row = SepaAccountIban::query()->where('account_uuid', $account->uuid)->firstOrFail();
            }
        }

        if ($row->iban !== null) {
            return Iban::fromString($row->iban);
        }

        $bankCode = $this->bankCode();
        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            // A random account number, so nobody can list our IBANs one after
            // another (legal review of 2026-12-18). Numbers already given out
            // stay as they are.
            $iban = Iban::lithuanian($bankCode, str_pad((string) random_int(1, 99_999_999_999), 11, '0', STR_PAD_LEFT));
            if (SepaAccountIban::query()->where('iban', $iban->value())->exists()) {
                continue;
            }

            try {
                Savepoint::forModel($row, fn () => SepaAccountIban::query()->whereKey($row->id)->whereNull('iban')->update(['iban' => $iban->value()]));
            } catch (UniqueConstraintViolationException) {
                continue;
            }

            $given = SepaAccountIban::query()->whereKey($row->id)->value('iban');
            if (is_string($given)) {
                return Iban::fromString($given);
            }
        }

        throw new RuntimeException('No free account number was found for a new IBAN.');
    }

    public function accountFor(Iban $iban): ?Account
    {
        $uuid = SepaAccountIban::query()->where('iban', $iban->value())->value('account_uuid');

        return is_string($uuid) ? Account::query()->withoutGlobalScopes()->where('uuid', $uuid)->first() : null;
    }

    private function bankCode(): string
    {
        $code = (string) config('sepa.bank_code', '');
        if (preg_match('/^\d{5}$/', $code) !== 1) {
            throw new RuntimeException('SEPA_BANK_CODE must be five digits before IBANs can be given out.');
        }

        return $code;
    }
}

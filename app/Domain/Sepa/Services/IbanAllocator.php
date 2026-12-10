<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Models\SepaAccountIban;
use App\Domain\Sepa\ValueObjects\Iban;
use Illuminate\Database\UniqueConstraintViolationException;
use RuntimeException;

/**
 * Gives each FinAegis account its own Lithuanian IBAN under the participant's
 * bank code (sepa.bank_code), and finds the account of an incoming IBAN.
 */
final class IbanAllocator
{
    public function forAccount(Account $account): Iban
    {
        $row = SepaAccountIban::query()->where('account_uuid', $account->uuid)->first();

        if (! $row instanceof SepaAccountIban) {
            try {
                $row = SepaAccountIban::query()->create(['account_uuid' => $account->uuid]);
            } catch (UniqueConstraintViolationException) {
                $row = SepaAccountIban::query()->where('account_uuid', $account->uuid)->firstOrFail();
            }
        }

        if ($row->iban !== null) {
            return Iban::fromString($row->iban);
        }

        $iban = Iban::lithuanian($this->bankCode(), str_pad((string) $row->id, 11, '0', STR_PAD_LEFT));
        SepaAccountIban::query()->whereKey($row->id)->whereNull('iban')->update(['iban' => $iban->value()]);

        return Iban::fromString((string) SepaAccountIban::query()->whereKey($row->id)->value('iban'));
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

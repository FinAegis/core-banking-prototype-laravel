<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi\Rails;

use App\Domain\Asset\Models\Asset;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\ValueObjects\Iban;
use InvalidArgumentException;
use Throwable;

/**
 * The switches and settings of the payment rails Finventi offers next to
 * SEPA credit transfers: SEPA Direct Debit, SWIFT and TARGET2. A rail works
 * only while its own switch is on and SEPA runs on the Finventi transport.
 */
final class FinventiRails
{
    /** The schemes of our payments that these rails handle. */
    public const array SCHEMES = [SepaScheme::SddCore, SepaScheme::Swift, SepaScheme::T2];

    public const array CHARGE_BEARERS = ['SHAR', 'DEBT', 'CRED'];

    public const array SETTLEMENT_METHODS = ['INDA', 'INGA'];

    public static function finventiOn(): bool
    {
        return (bool) config('sepa.enabled', false) && config('sepa.transport') === 'finventi';
    }

    public static function collectionsOn(): bool
    {
        return self::finventiOn() && (bool) config('sepa.finventi.sdd.collections_enabled', false);
    }

    public static function debitsOn(): bool
    {
        return self::finventiOn() && (bool) config('sepa.finventi.sdd.debits_enabled', false);
    }

    public static function swiftOn(): bool
    {
        return self::finventiOn() && (bool) config('sepa.finventi.swift.enabled', false);
    }

    public static function t2On(): bool
    {
        return self::finventiOn() && (bool) config('sepa.finventi.t2.enabled', false);
    }

    public static function isRail(SepaScheme $scheme): bool
    {
        return in_array($scheme, self::SCHEMES, true);
    }

    /**
     * The currencies a customer may send by SWIFT, in upper case.
     *
     * @return list<string>
     */
    public static function swiftCurrencies(): array
    {
        $codes = array_map(fn (string $code): string => strtoupper(trim($code)), explode(',', (string) config('sepa.finventi.swift.currencies', 'EUR')));

        return array_values(array_unique(array_filter($codes, fn (string $code): bool => preg_match('/^[A-Z]{3}$/', $code) === 1)));
    }

    /**
     * The names of the rails whose switch is on, as people read them.
     *
     * @return list<string>
     */
    public static function switchedOn(): array
    {
        return array_values(array_filter([
            (bool) config('sepa.finventi.sdd.collections_enabled', false) ? 'SEPA direct debit collections' : null,
            (bool) config('sepa.finventi.sdd.debits_enabled', false) ? 'SEPA direct debits against our customers' : null,
            (bool) config('sepa.finventi.swift.enabled', false) ? 'SWIFT' : null,
            (bool) config('sepa.finventi.t2.enabled', false) ? 'T2' : null,
        ]));
    }

    /**
     * What is wrong with the settings of the rails that are on. Empty means
     * nothing is wrong, or no rail is on.
     *
     * @return list<string>
     */
    public static function problems(): array
    {
        if (self::switchedOn() === []) {
            return [];
        }

        $problems = [];
        if (! self::finventiOn()) {
            $problems[] = 'a Finventi rail is on, but it works only with SEPA_ENABLED=true and SEPA_TRANSPORT=finventi';
        }

        if ((bool) config('sepa.finventi.swift.enabled', false)) {
            $problems = array_merge($problems, self::swiftProblems());
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private static function swiftProblems(): array
    {
        $problems = [];

        $iban = trim((string) config('sepa.finventi.swift.settlement_iban', ''));
        try {
            Iban::fromString($iban);
        } catch (InvalidArgumentException) {
            $problems[] = 'SEPA_FINVENTI_SWIFT_SETTLEMENT_IBAN is not a valid IBAN of the settlement account';
        }

        $bic = strtoupper(trim((string) config('sepa.finventi.swift.settlement_bic', '')));
        if ($bic !== '' && preg_match('/^[A-Z0-9]{8}([A-Z0-9]{3})?$/', $bic) !== 1) {
            $problems[] = 'SEPA_FINVENTI_SWIFT_SETTLEMENT_BIC is not a BIC';
        }

        if (! in_array((string) config('sepa.finventi.swift.charge_bearer', 'SHAR'), self::CHARGE_BEARERS, true)) {
            $problems[] = 'SEPA_FINVENTI_SWIFT_CHARGE_BEARER must be SHAR, DEBT or CRED';
        }

        if (! in_array((string) config('sepa.finventi.swift.settlement_method', 'INDA'), self::SETTLEMENT_METHODS, true)) {
            $problems[] = 'SEPA_FINVENTI_SWIFT_SETTLEMENT_METHOD must be INDA or INGA';
        }

        $currencies = self::swiftCurrencies();
        if ($currencies === []) {
            $problems[] = 'SEPA_FINVENTI_SWIFT_CURRENCIES names no currency';
        }

        try {
            $known = Asset::query()->whereIn('code', $currencies)->where('precision', 2)->pluck('code')->all();
        } catch (Throwable) {
            $known = [];
        }
        $unknown = array_diff($currencies, $known);
        if ($unknown !== []) {
            $problems[] = 'SEPA_FINVENTI_SWIFT_CURRENCIES names currencies that are not ledger assets with two decimals: ' . implode(', ', $unknown);
        }

        return $problems;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

/**
 * The country of the other bank of a payment, and what it means for
 * screening (legal review of 2026-12-18, points M3 and M9).
 */
final class CounterpartyCountry
{
    public const string MEASURE_LIST = 'Country measure';

    /**
     * The countries of the other party's bank that we can read: the IBAN's
     * (when the account is an IBAN), the BIC's (letters 5 and 6; the first
     * four may hold digits) and a country given on its own (SWIFT). The
     * payer types the BIC and the country, so every one counts: none of them
     * can lower the check.
     *
     * @return list<string>
     */
    public static function of(?string $account, ?string $bic, ?string $country = null): array
    {
        $countries = [];
        $account = strtoupper((string) preg_replace('/\s+/', '', (string) $account));
        if (preg_match('/^([A-Z]{2})[0-9]{2}[A-Z0-9]{8,30}$/', $account, $match) === 1) {
            $countries[] = $match[1];
        }
        $bic = strtoupper(trim((string) $bic));
        if (preg_match('/^[A-Z0-9]{4}([A-Z]{2})[A-Z0-9]{2}([A-Z0-9]{3})?$/', $bic, $match) === 1) {
            $countries[] = $match[1];
        }
        $country = strtoupper(trim((string) $country));
        if (preg_match('/^[A-Z]{2}$/', $country) === 1) {
            $countries[] = $country;
        }

        return array_values(array_unique($countries));
    }

    /**
     * Whether an instant payment may not be screened one by one: every
     * country of the other bank is in the European Union, so both banks are.
     *
     * @param list<string> $countries
     */
    public static function instantScreeningBanned(array $countries): bool
    {
        $eu = (array) config('sepa.screening.instant_ban_countries', []);
        foreach ($countries as $country) {
            if (! in_array($country, $eu, true)) {
                return false;
            }
        }

        return $countries !== [];
    }

    /**
     * The first of the other bank's countries that is under a measure.
     *
     * @param list<string> $countries
     */
    public static function blocked(array $countries): ?string
    {
        $blocked = (array) config('sepa.screening.blocked_countries', []);
        foreach ($countries as $country) {
            if (in_array($country, $blocked, true)) {
                return $country;
            }
        }

        return null;
    }

    /**
     * The hit recorded for a payment with a bank in a blocked country. It
     * has no list entry, so an operator's release stores no clearance: each
     * payment is decided on its own.
     *
     * @return array<string, mixed>
     */
    public static function measureHit(string $country): array
    {
        return ['list' => self::MEASURE_LIST, 'matched_name' => $country, 'entity_key' => null, 'kind' => 'country', 'via' => 'country'];
    }
}

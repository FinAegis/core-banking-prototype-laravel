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
     * The country in the BIC (letters 5 and 6) when there is a valid one,
     * otherwise the IBAN's country.
     */
    public static function of(string $iban, ?string $bic): string
    {
        $bic = strtoupper(trim((string) $bic));
        if (preg_match('/^[A-Z]{4}([A-Z]{2})[A-Z0-9]{2}([A-Z0-9]{3})?$/', $bic, $match) === 1) {
            return $match[1];
        }

        return strtoupper(substr(trim($iban), 0, 2));
    }

    /**
     * Whether an instant payment with a bank in this country may not be
     * screened one by one: both banks are in the European Union.
     */
    public static function instantScreeningBanned(string $country): bool
    {
        return in_array($country, (array) config('sepa.screening.instant_ban_countries', []), true);
    }

    public static function blocked(string $country): bool
    {
        return in_array($country, (array) config('sepa.screening.blocked_countries', []), true);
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

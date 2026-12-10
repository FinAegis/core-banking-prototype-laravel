<?php

declare(strict_types=1);

namespace App\Domain\Sepa\ValueObjects;

use InvalidArgumentException;

/**
 * An IBAN of a SEPA country (ISO 13616): known country, its length, and the
 * mod-97 check. Spaces are taken out and letters made upper case.
 */
final readonly class Iban
{
    /**
     * IBAN length per SEPA country.
     */
    private const array SEPA_LENGTHS = [
        'AD' => 24, 'AL' => 28, 'AT' => 20, 'BE' => 16, 'BG' => 22, 'CH' => 21, 'CY' => 28, 'CZ' => 24,
        'DE' => 22, 'DK' => 18, 'EE' => 20, 'ES' => 24, 'FI' => 18, 'FR' => 27, 'GB' => 22, 'GI' => 23,
        'GR' => 27, 'HR' => 21, 'HU' => 28, 'IE' => 22, 'IS' => 26, 'IT' => 27, 'LI' => 21, 'LT' => 20,
        'LU' => 20, 'LV' => 21, 'MC' => 27, 'MD' => 24, 'ME' => 22, 'MK' => 19, 'MT' => 31, 'NL' => 18,
        'NO' => 15, 'PL' => 28, 'PT' => 25, 'RO' => 24, 'SE' => 24, 'SI' => 19, 'SK' => 24, 'SM' => 27,
        'VA' => 22,
    ];

    private function __construct(private string $value)
    {
    }

    public static function fromString(string $raw): self
    {
        $iban = strtoupper(str_replace(' ', '', trim($raw)));

        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{1,30}$/', $iban) !== 1) {
            throw new InvalidArgumentException('The IBAN is not valid.');
        }

        $length = self::SEPA_LENGTHS[substr($iban, 0, 2)] ?? null;
        if ($length === null || strlen($iban) !== $length || self::mod97($iban) !== 1) {
            throw new InvalidArgumentException('The IBAN is not valid.');
        }

        return new self($iban);
    }

    /**
     * A Lithuanian IBAN: LT, check digits, five-digit bank code, eleven-digit
     * account number.
     */
    public static function lithuanian(string $bankCode, string $accountNumber): self
    {
        if (preg_match('/^\d{5}$/', $bankCode) !== 1 || preg_match('/^\d{11}$/', $accountNumber) !== 1) {
            throw new InvalidArgumentException('A Lithuanian IBAN needs a five-digit bank code and an eleven-digit account number.');
        }

        $bban = $bankCode . $accountNumber;
        $check = 98 - self::mod97('LT00' . $bban);

        return self::fromString(sprintf('LT%02d%s', $check, $bban));
    }

    public static function isSepaCountry(string $countryCode): bool
    {
        return isset(self::SEPA_LENGTHS[strtoupper($countryCode)]);
    }

    public function value(): string
    {
        return $this->value;
    }

    public function country(): string
    {
        return substr($this->value, 0, 2);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    private static function mod97(string $iban): int
    {
        $rearranged = substr($iban, 4) . substr($iban, 0, 4);
        $digits = '';
        foreach (str_split($rearranged) as $char) {
            $digits .= ctype_alpha($char) ? (string) (ord($char) - 55) : $char;
        }

        return (int) bcmod($digits, '97');
    }
}

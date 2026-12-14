<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi\Rails;

/**
 * The SEPA Creditor Identifier that names the party collecting a direct
 * debit. It is a country code, two check digits, a three-character business
 * code that the check ignores, and the national identifier. The check digits
 * follow ISO 7064 Mod 97-10, as in an IBAN.
 */
final class CreditorIdentifier
{
    public static function normalise(string $value): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', $value));
    }

    public static function isValid(string $value): bool
    {
        $id = self::normalise($value);
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{3}[A-Z0-9]{1,28}$/', $id) !== 1) {
            return false;
        }

        // The national identifier, then the country code and check digits.
        $digits = '';
        foreach (str_split(substr($id, 7) . substr($id, 0, 4)) as $char) {
            $digits .= ctype_alpha($char) ? (string) (ord($char) - 55) : $char;
        }

        return bcmod($digits, '97') === '1';
    }
}

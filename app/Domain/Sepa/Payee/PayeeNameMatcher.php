<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Payee;

use Illuminate\Support\Str;

/**
 * Compares the name a payer typed with the account holder's name. Case,
 * accents, punctuation, word order and legal-form words (UAB, Ltd, GmbH)
 * do not count. Initials, and names at least 85% alike, are a close match.
 */
final class PayeeNameMatcher
{
    private const array LEGAL_FORMS = ['uab', 'ab', 'ltd', 'gmbh', 'sa', 'bv'];

    private const float CLOSE = 0.85;

    public function compare(string $holderName, string $givenName): PayeeMatch
    {
        $holder = self::words($holderName);
        $given = self::words($givenName);

        if ($holder === [] || $given === []) {
            return PayeeMatch::NoMatch;
        }

        if ($holder === $given) {
            return PayeeMatch::Match;
        }

        $sortedHolder = $holder;
        $sortedGiven = $given;
        sort($sortedHolder);
        sort($sortedGiven);
        if ($sortedHolder === $sortedGiven) {
            return PayeeMatch::Match;
        }

        if (self::initialsOf($holder, $given) || self::initialsOf($given, $holder)) {
            return PayeeMatch::CloseMatch;
        }

        $a = implode(' ', $holder);
        $b = implode(' ', $given);
        $similarity = 1 - levenshtein($a, $b) / max(strlen($a), strlen($b));

        return $similarity >= self::CLOSE ? PayeeMatch::CloseMatch : PayeeMatch::NoMatch;
    }

    /**
     * @return list<string>
     */
    private static function words(string $name): array
    {
        $ascii = strtolower(Str::ascii($name));
        $plain = trim(preg_replace('/[^a-z0-9]+/', ' ', $ascii) ?? '');

        return array_values(array_filter(
            $plain === '' ? [] : explode(' ', $plain),
            static fn (string $word): bool => ! in_array($word, self::LEGAL_FORMS, true),
        ));
    }

    /**
     * Each word of $short is the same word of $full, or its first letter
     * ("j smith" against "john smith"); at least one is an initial and at
     * least one is a whole word. Initials alone ("j j") never match, so a
     * close match cannot be used to read the holder's name letter by letter.
     *
     * @param list<string> $short
     * @param list<string> $full
     */
    private static function initialsOf(array $short, array $full): bool
    {
        if (count($short) !== count($full)) {
            return false;
        }

        $initials = 0;
        $whole = 0;
        foreach ($short as $i => $word) {
            if ($word === $full[$i]) {
                $whole += strlen($word) > 1 ? 1 : 0;

                continue;
            }
            if (strlen($word) === 1 && str_starts_with($full[$i], $word)) {
                $initials++;

                continue;
            }

            return false;
        }

        return $initials > 0 && $whole > 0;
    }
}

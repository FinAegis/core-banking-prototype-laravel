<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Payee;

use Illuminate\Support\Str;

/**
 * Compares the name a payer typed with the account holder's name. Case,
 * accents, punctuation, word order and legal-form words (UAB, MB, VšĮ, SIA,
 * OÜ, Ltd, GmbH) do not count.
 *
 * A close match reveals the holder's name, so it follows the legal review
 * of 2026-12-18 and never a likeness of the whole name. The surname (the
 * holder's last word) must be whole and may have one wrong letter from five
 * letters and two from eight; a shorter surname must be exact. Every other
 * word may be the same, its initial, or one letter off.
 */
final class PayeeNameMatcher
{
    private const array LEGAL_FORMS = [
        'uab', 'ab', 'mb', 'vsi', 'ii', 'kb', 'tub', 'sia', 'ou', 'as',
        'ltd', 'gmbh', 'sa', 'bv',
    ];

    /**
     * @param  bool  $person  the holder is a person (a verified identity), so
     *                        short words that look like legal forms ("Ou",
     *                        "As") are part of the name and are kept
     */
    public function compare(string $holderName, string $givenName, bool $person = false): PayeeMatch
    {
        $holder = self::words($holderName, $person);
        $given = self::words($givenName, $person);

        if ($holder === [] || $given === []) {
            return PayeeMatch::NoMatch;
        }

        $sortedHolder = $holder;
        $sortedGiven = $given;
        sort($sortedHolder);
        sort($sortedGiven);
        if ($sortedHolder === $sortedGiven) {
            return PayeeMatch::Match;
        }

        if (count($holder) !== count($given)) {
            return PayeeMatch::NoMatch;
        }

        return self::close($holder, $given) || self::close($holder, array_reverse($given))
            ? PayeeMatch::CloseMatch
            : PayeeMatch::NoMatch;
    }

    /**
     * @return list<string>
     */
    private static function words(string $name, bool $person = false): array
    {
        $ascii = strtolower(Str::ascii($name));
        $plain = trim(preg_replace('/[^a-z0-9]+/', ' ', $ascii) ?? '');

        return array_values(array_filter(
            $plain === '' ? [] : explode(' ', $plain),
            static fn (string $word): bool => $person || ! in_array($word, self::LEGAL_FORMS, true),
        ));
    }

    /**
     * Each word of $given against the word of $holder in the same place.
     * The surname must be whole, so initials alone ("j j") never match and
     * a close match cannot be used to read a name letter by letter.
     *
     * @param list<string> $holder
     * @param list<string> $given
     */
    private static function close(array $holder, array $given): bool
    {
        $last = count($holder) - 1;

        foreach ($holder as $i => $word) {
            $typed = $given[$i];
            if ($word === $typed) {
                continue;
            }

            if ($i === $last) {
                if (levenshtein($word, $typed) > self::surnameTolerance($word)) {
                    return false;
                }

                continue;
            }

            $initial = (strlen($typed) === 1 && str_starts_with($word, $typed))
                || (strlen($word) === 1 && str_starts_with($typed, $word));
            $oneOff = min(strlen($word), strlen($typed)) >= 3 && levenshtein($word, $typed) === 1;
            if (! $initial && ! $oneOff) {
                return false;
            }
        }

        return true;
    }

    private static function surnameTolerance(string $surname): int
    {
        $length = strlen($surname);

        return match (true) {
            $length >= 8 => 2,
            $length >= 5 => 1,
            default      => 0,
        };
    }
}

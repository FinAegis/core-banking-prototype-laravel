<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

use DOMElement;
use Illuminate\Support\Carbon;

/**
 * The birth dates of a listed person, kept as comma-separated tokens:
 * "1970-05-14" (a full date), "1985-03" (a month), "1971" (a year) or
 * "1990..1992" (a range of years). A "~" in front marks a date the list
 * gives as approximate ("circa"), which widens it by one year either side.
 *
 * A listed person whose dates all rule out the subject's birth date is not
 * the subject. Nothing is ruled out unless both sides have a date, and a
 * date in another calendar (the list has a few Islamic ones) or a token that
 * cannot be read keeps the person, because it may be the subject's date.
 */
final class SanctionsBirthDates
{
    /**
     * The tokens of an entity's birthdate elements, or null when it has none.
     *
     * @param iterable<DOMElement> $elements
     */
    public static function fromElements(iterable $elements): ?string
    {
        $tokens = [];
        foreach ($elements as $element) {
            $token = self::token($element);
            if ($token !== null) {
                $tokens[$token] = true;
            }
        }

        return $tokens === [] ? null : mb_substr(implode(',', array_keys($tokens)), 0, 1000);
    }

    /**
     * The tokens written out in words for people, such as "1 July 1966,
     * about 1968 and between 1970 and 1972".
     */
    public static function describe(string $tokens): string
    {
        $words = [];
        foreach (explode(',', $tokens) as $token) {
            $token = trim($token);
            if ($token !== '') {
                $words[] = self::inWords($token);
            }
        }
        if (count($words) < 2) {
            return $words[0] ?? '';
        }
        $last = array_pop($words);

        return implode(', ', $words) . ' and ' . $last;
    }

    private static function inWords(string $token): string
    {
        $about = str_starts_with($token, '~') ? 'about ' : '';
        $token = ltrim($token, '~');

        if (preg_match('/^(\d{4})\.\.(\d{4})$/', $token, $range) === 1) {
            return ($about !== '' ? 'roughly between ' : 'between ') . $range[1] . ' and ' . $range[2];
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $token, $day) === 1 && checkdate((int) $day[2], (int) $day[3], (int) $day[1])) {
            return $about . Carbon::createFromDate((int) $day[1], (int) $day[2], (int) $day[3])->format('j F Y');
        }
        if (preg_match('/^(\d{4})-(\d{2})$/', $token, $month) === 1 && checkdate((int) $month[2], 1, (int) $month[1])) {
            return $about . Carbon::createFromDate((int) $month[1], (int) $month[2], 1)->format('F Y');
        }
        if (preg_match('/^\d{4}$/', $token) === 1) {
            return $about . $token;
        }

        return 'a date that cannot be read';
    }

    /**
     * True when the subject's birth date (Y-m-d) fits none of the tokens.
     */
    public static function excludes(?string $tokens, ?string $birthDate): bool
    {
        if ($tokens === null || $tokens === '' || $birthDate === null) {
            return false;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $birthDate, $date) !== 1) {
            return false;
        }

        $year = (int) $date[1];
        $readable = false;
        foreach (explode(',', $tokens) as $token) {
            $fits = self::fits(trim($token), $year, $birthDate);
            if ($fits === null) {
                // A date we cannot read could be the subject's.
                return false;
            }
            $readable = true;
            if ($fits) {
                return false;
            }
        }

        return $readable;
    }

    /**
     * Whether one token fits the date, or null when the token cannot be read.
     */
    private static function fits(string $token, int $year, string $date): ?bool
    {
        $circa = str_starts_with($token, '~');
        $token = ltrim($token, '~');

        if (preg_match('/^(\d{4})\.\.(\d{4})$/', $token, $range) === 1) {
            return $year >= (int) $range[1] - ($circa ? 1 : 0) && $year <= (int) $range[2] + ($circa ? 1 : 0);
        }

        if (preg_match('/^(\d{4})(-\d{2})?(-\d{2})?$/', $token, $parts) !== 1) {
            return null;
        }

        if ($circa) {
            return abs($year - (int) $parts[1]) <= 1;
        }

        return str_starts_with($date, $token);
    }

    private static function token(DOMElement $element): ?string
    {
        $calendar = strtoupper(trim($element->getAttribute('calendarType')));
        if ($calendar !== '' && $calendar !== 'GREGORIAN') {
            return '?';
        }

        $circa = $element->getAttribute('circa') === 'true' ? '~' : '';
        $from = trim($element->getAttribute('yearRangeFrom'));
        $to = trim($element->getAttribute('yearRangeTo'));
        if (preg_match('/^\d{4}$/', $from) === 1 && preg_match('/^\d{4}$/', $to) === 1) {
            return $circa . $from . '..' . $to;
        }

        $full = trim($element->getAttribute('birthdate'));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $full) === 1) {
            return $circa . $full;
        }

        $year = trim($element->getAttribute('year'));
        if (preg_match('/^\d{4}$/', $year) !== 1) {
            return null;
        }

        $month = (int) $element->getAttribute('monthOfYear');

        return $circa . $year . ($month >= 1 && $month <= 12 ? sprintf('-%02d', $month) : '');
    }
}

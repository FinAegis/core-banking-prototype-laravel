<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

/**
 * Decides whether a normalised subject name hits a normalised listed name.
 * The owner's rule (2026-12-11): a similar name counts as a hit. The money is
 * then frozen, and an operator releases it after checking.
 *
 * Words are compared as a set (a repeated word counts once). Two words are
 * "alike" when they are equal, or when both have at least five letters and
 * differ by one letter (two for words of eight letters or more): YEVGENY and
 * YEVGENIY, ALEKSANDR and ALEXANDR, WLADIMIR and VLADIMIR. Since the legal
 * review of 2026-12-18 (point S4) they are also alike when:
 * - they have the same stem after a Lithuanian ending is taken off, with at
 *   least four letters left: PUTIN and PUTINAS, KAZLAUSKAS and KAZLAUSKIENE;
 * - both have at least five letters and their transliteration keys (of the
 *   stems) are equal or differ by one letter (two from eight letters):
 *   LAWROW and LAVROV, SCHOIGU and SHOIGU, JEVGENIJUS and YEVGENIY.
 *
 * 1. The same words in any order hit, for strong and weak names.
 * 2. A strong listed name hits a subject that holds an alike word for each of
 *    its words ("SADDAM HUSSEIN AL TIKRITI JUNIOR").
 * 3. A strong listed person hits a subject whose words are all alike to words
 *    of the listed name, when the subject also holds the listed name's first
 *    and last word: a payment often leaves out the middle name or patronymic
 *    ("VLADIMIR PUTIN" against "VLADIMIR VLADIMIROVICH PUTIN"). Two common
 *    words from the middle of a long name do not hit, and neither does a short
 *    company name inside a longer listed one.
 * 4. A strong listed name of two or more words at least 85% alike to the
 *    subject hits, with the words sorted on both sides.
 *
 * 5. A strong listed company whose name, without legal-form words such as
 *    "Public Joint Stock Company", is one distinctive word hits a subject
 *    that holds that word ("SBERBANK OF RUSSIA" against "SBERBANK").
 *    Distinctive means seven letters or more and not on COMMON_COMPANY_WORDS:
 *    measured on the list of 2026-12-11, six-letter words (MAXIMA, AURORA,
 *    SIGNAL) and ordinary words hit ordinary companies.
 *
 * 6. A strong listed person of two or more words hits a subject of exactly
 *    two words: an initial equal to the first letter of the listed first
 *    word, and a word alike to the listed last word of five letters or more
 *    ("V. PUTIN" and "PUTIN V." against "VLADIMIR VLADIMIROVICH PUTIN").
 *
 * Rules 2 and 3 ignore one-letter words and need at least two other words
 * with six letters or more between them, so initials ("E S") hit nobody.
 * Otherwise a one-word listed name only hits the same single word. Weak
 * names (strong="false") only hit through rule 1.
 */
final class SanctionsNameMatcher
{
    public const float SIMILAR = 0.85;

    private const int MIN_FUZZY_LENGTH = 4;

    private const float MAX_LENGTH_DIFFERENCE = 0.15;

    private const int MIN_CONTAINED_LETTERS = 6;

    private const int MIN_COMPANY_WORD_LETTERS = 7;

    private const int MIN_STEM_LETTERS = 4;

    private const int MIN_KEY_LETTERS = 5;

    private const int MIN_SURNAME_LETTERS = 5;

    /** Lithuanian name endings, longest first. */
    private const array LITHUANIAN_ENDINGS = ['IENE', 'AITE', 'IUS', 'YTE', 'UTE', 'ONE', 'AS', 'IS', 'YS', 'US'];

    /** Spellings of the same sound in the transliterations payments use. */
    private const array TRANSLITERATION = [
        'SCH' => 'S', 'SH' => 'S', 'SZ' => 'S', 'CH' => 'H', 'KH' => 'H', 'ZH' => 'Z', 'PH' => 'F', 'CK' => 'K',
        'X'   => 'KS', 'W' => 'V', 'Y' => 'I', 'J' => 'I', 'Q' => 'K',
    ];

    /** Words that only describe the legal form of a listed company. */
    private const array COMPANY_FORM_WORDS = [
        'PUBLIC', 'JOINT', 'STOCK', 'COMPANY', 'CLOSED', 'OPEN', 'LIABILITY', 'LIMITED', 'OF', 'THE', 'AND',
        'SOCIETY', 'TYPE', 'FEDERAL', 'STATE', 'UNITARY', 'ENTERPRISE', 'GROUP', 'HOLDING', 'INTERNATIONAL',
        // Russian legal forms written out in Latin letters.
        'OBSHCHESTVO', 'OGRANICHENNOI', 'OGRANICHENNOY', 'OTVETSTVENNOSTYU', 'AKTSIONERNOE', 'AKTSIONERNOYE',
        'PUBLICHNOE', 'PUBLICHNOYE', 'ZAKRYTOE', 'ZAKRYTOYE', 'OTKRYTOE', 'OTKRYTOYE',
    ];

    /**
     * One-word listed company names of seven letters or more that are
     * ordinary words, place or family names, or common in company names.
     * Taken from the list of 2026-12-11; look at it again when the list
     * grows. A false hit can also be cleared by an operator.
     */
    private const array COMMON_COMPANY_WORDS = [
        'ADMIRAL', 'AEROSCAN', 'AEROSKAN', 'ALBATROS', 'ALBATROSS', 'AVALAND', 'AVANGARD', 'BATTALION', 'BRIGADE',
        'BRIGANTINA', 'BRIGHTMILE', 'DIAMVILLE', 'DOOSTAN', 'DYNASTY', 'ECHELON', 'ECOPROM', 'EKOPROM', 'ENERGIYA',
        'ENGINEERING', 'FARADAY', 'GARNIZON', 'GATEWAYS', 'GORIZONT', 'GORTENSIA', 'GORTENZIYA', 'HORIZON',
        'HORIZONT', 'HORTENSIA', 'HYDRANGEA', 'ILIADIS', 'ILYUSHIN', 'INTEGRAL', 'ISLAMIC', 'ISTIKAMET', 'JAMIYAT',
        'KATARJI', 'KATERJI', 'KHATIRJI', 'KHAYBAR', 'KHEIBAR', 'MEGATRADE', 'MERCURY', 'MERKURIY', 'MILIHOUSE',
        'NEPTUNE', 'NEPTUNUS', 'NOVAPORT', 'NOVOPORT', 'OSNOVATA', 'PETROPAVLOVSK', 'PLASMA', 'PLOSHCHAD',
        'POLYMER', 'POSITIVE', 'PROMTECH', 'QATARJI', 'QATIRJI', 'RADIOLAYN', 'RADIOLINE', 'REFINERY', 'SABALAN',
        'SARATOV', 'SEALEADERS', 'SENTINELS', 'SHABAAB', 'SISTEMA', 'SOLANGE', 'STRONTIUM', 'STRUKTURA',
        'TIDEWATER', 'TUKIKOHTA', 'TYPHOON', 'VALFAJR', 'ZAKLADNA',
    ];

    public function matches(string $subject, string $listed, bool $strong, bool $person = true): bool
    {
        $subjectWords = self::words($subject);
        $listedWords = self::words($listed);
        if ($subjectWords === [] || $listedWords === []) {
            return false;
        }

        $sortedSubject = $subjectWords;
        $sortedListed = $listedWords;
        sort($sortedSubject);
        sort($sortedListed);
        if ($sortedSubject === $sortedListed) {
            return true;
        }

        if (! $strong) {
            return false;
        }

        $subjectLong = self::withoutInitials($subjectWords);
        $listedLong = self::withoutInitials($listedWords);

        if (self::significant($listedLong) && self::allAlikeIn($listedLong, $subjectLong)) {
            return true;
        }

        if ($person && self::shortenedPerson($subjectLong, $listedLong)) {
            return true;
        }

        if (! $person && self::distinctiveCompanyWordIn($listedWords, $subjectWords)) {
            return true;
        }

        if ($person && self::initialAndSurname($subjectWords, $listedWords)) {
            return true;
        }

        return count($listedWords) >= 2 && self::similar(implode(' ', $sortedSubject), implode(' ', $sortedListed));
    }

    /**
     * Rule 3: the subject is the listed person's name with words left out,
     * and still holds its first and last word.
     *
     * @param list<string> $subject
     * @param list<string> $listed
     */
    private static function shortenedPerson(array $subject, array $listed): bool
    {
        if (! self::significant($subject) || count($listed) < 2) {
            return false;
        }

        $ends = [$listed[0], $listed[count($listed) - 1]];

        return self::allAlikeIn($subject, $listed) && self::allAlikeIn($ends, $subject);
    }

    /**
     * Rule 5: the listed company is one distinctive word, and the subject
     * holds it among other words.
     *
     * @param list<string> $listed
     * @param list<string> $subject
     */
    private static function distinctiveCompanyWordIn(array $listed, array $subject): bool
    {
        $core = array_values(array_diff($listed, self::COMPANY_FORM_WORDS));
        if (count($core) !== 1 || count($subject) < 2) {
            return false;
        }

        $word = $core[0];

        return strlen($word) >= self::MIN_COMPANY_WORD_LETTERS
            && ctype_alpha($word)
            && ! in_array($word, self::COMMON_COMPANY_WORDS, true)
            && in_array($word, $subject, true);
    }

    /**
     * Whether a listed name stands in a payment's purpose text (legal review
     * of 2026-12-18, point M9). Only strong names count, and words count
     * only when they stand next to each other, each alike.
     *
     * - The whole listed name, in the listed order.
     * - A person: the first and the last listed word, in either order (the
     *   middle name left out), or the first name's initial and the surname
     *   of five letters or more, in either order.
     * - A company: its words without the legal form. A single word left
     *   hits only when it is distinctive (seven letters or more, not a
     *   common word) and the same word stands in the text.
     *
     * @param list<string> $text the normalised words of the text, in order
     */
    public static function inText(array $text, string $listed, bool $strong, bool $person): bool
    {
        $words = array_values(array_filter(explode(' ', $listed), static fn (string $word): bool => $word !== ''));
        if (! $strong || $text === [] || $words === []) {
            return false;
        }

        $core = $person ? $words : array_values(array_filter(
            array_diff($words, self::COMPANY_FORM_WORDS),
            static fn (string $word): bool => strlen($word) > 1,
        ));
        if (count($core) === 1) {
            return self::distinctive($core[0]) && in_array($core[0], $text, true);
        }

        if (self::significant(self::withoutInitials($words)) && self::sequenceIn($words, $text)) {
            return true;
        }

        if (! $person) {
            return self::significant($core) && self::sequenceIn($core, $text);
        }

        $first = $words[0];
        $last = $words[count($words) - 1];
        $pairInText = self::sequenceIn([$first, $last], $text) || self::sequenceIn([$last, $first], $text);
        if ($pairInText && self::significant(self::withoutInitials([$first, $last]))) {
            return true;
        }

        if (strlen($last) < self::MIN_SURNAME_LETTERS) {
            return false;
        }
        for ($i = 0; $i + 1 < count($text); $i++) {
            [$a, $b] = [$text[$i], $text[$i + 1]];
            if (($a === $first[0] && self::alike($b, $last)) || ($b === $first[0] && self::alike($a, $last))) {
                return true;
            }
        }

        return false;
    }

    /**
     * A single word that is rare enough to stand for a company on its own.
     */
    private static function distinctive(string $word): bool
    {
        return strlen($word) >= self::MIN_COMPANY_WORD_LETTERS
            && ctype_alpha($word)
            && ! in_array($word, self::COMMON_COMPANY_WORDS, true)
            && ! in_array($word, self::COMPANY_FORM_WORDS, true);
    }

    /**
     * @param list<string> $words
     * @param list<string> $text
     */
    private static function sequenceIn(array $words, array $text): bool
    {
        $length = count($words);
        for ($start = 0; $start + $length <= count($text); $start++) {
            $all = true;
            for ($i = 0; $i < $length; $i++) {
                if (! self::alike($words[$i], $text[$start + $i])) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rule 6: an initial and the surname, in either order.
     *
     * @param list<string> $subject
     * @param list<string> $listed
     */
    private static function initialAndSurname(array $subject, array $listed): bool
    {
        if (count($subject) !== 2 || count($listed) < 2) {
            return false;
        }

        $surname = $listed[count($listed) - 1];
        if (strlen($surname) < self::MIN_SURNAME_LETTERS) {
            return false;
        }

        $initial = $listed[0][0];
        foreach ([[0, 1], [1, 0]] as [$i, $other]) {
            if ($subject[$i] === $initial && self::alike($subject[$other], $surname)) {
                return true;
            }
        }

        return false;
    }

    public static function alike(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }

        $stemA = self::stem($a);
        $stemB = self::stem($b);
        if ($stemA === $stemB && strlen($stemA) >= self::MIN_STEM_LETTERS) {
            return true;
        }

        $shorter = min(strlen($a), strlen($b));
        if ($shorter < 5) {
            return false;
        }

        if (levenshtein($a, $b) <= ($shorter >= 8 ? 2 : 1)) {
            return true;
        }

        $keyA = self::transliterate($stemA);
        $keyB = self::transliterate($stemB);
        $shorterKey = min(strlen($keyA), strlen($keyB));

        return $shorterKey >= self::MIN_KEY_LETTERS && levenshtein($keyA, $keyB) <= ($shorterKey >= 8 ? 2 : 1);
    }

    /**
     * The word without a Lithuanian ending, when at least four letters stay.
     */
    public static function stem(string $word): string
    {
        foreach (self::LITHUANIAN_ENDINGS as $ending) {
            if (str_ends_with($word, $ending) && strlen($word) - strlen($ending) >= self::MIN_STEM_LETTERS) {
                return substr($word, 0, -strlen($ending));
            }
        }

        return $word;
    }

    /**
     * The word's transliteration key: one spelling for each sound, doubled
     * letters once.
     */
    public static function transliterate(string $word): string
    {
        return (string) preg_replace('/(.)\1+/', '$1', strtr($word, self::TRANSLITERATION));
    }

    /**
     * The key a word is found under in a list index: the transliteration
     * key of its stem. Words that are alike through an ending or a
     * transliteration share it, or differ from it by a letter or two.
     */
    public static function key(string $word): string
    {
        return self::transliterate(self::stem($word));
    }

    /**
     * @param list<string> $needles
     * @param list<string> $haystack
     */
    private static function allAlikeIn(array $needles, array $haystack): bool
    {
        foreach ($needles as $needle) {
            $found = false;
            foreach ($haystack as $word) {
                if (self::alike($needle, $word)) {
                    $found = true;
                    break;
                }
            }
            if (! $found) {
                return false;
            }
        }

        return true;
    }

    /**
     * At least two words, with six letters or more between them.
     *
     * @param list<string> $words
     */
    private static function significant(array $words): bool
    {
        return count($words) >= 2 && strlen(implode('', $words)) >= self::MIN_CONTAINED_LETTERS;
    }

    private static function similar(string $a, string $b): bool
    {
        $shorter = min(strlen($a), strlen($b));
        $longer = max(strlen($a), strlen($b));
        if ($shorter < self::MIN_FUZZY_LENGTH || ($longer - $shorter) / $longer > self::MAX_LENGTH_DIFFERENCE) {
            return false;
        }

        return 1 - levenshtein($a, $b) / $longer >= self::SIMILAR;
    }

    /**
     * The distinct words in their order.
     *
     * @return list<string>
     */
    private static function words(string $name): array
    {
        return array_values(array_unique(array_filter(explode(' ', $name), static fn (string $word): bool => $word !== '')));
    }

    /**
     * @param list<string> $words
     *
     * @return list<string>
     */
    private static function withoutInitials(array $words): array
    {
        return array_values(array_filter($words, static fn (string $word): bool => strlen($word) > 1));
    }
}

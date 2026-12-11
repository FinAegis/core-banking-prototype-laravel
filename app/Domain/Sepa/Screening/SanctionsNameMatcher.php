<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

/**
 * Decides whether a normalised subject name hits a normalised listed name.
 * The owner's rule (2026-12-11): a similar name counts as a hit. The money is
 * then frozen, and an operator releases it after checking.
 *
 * 1. The same words in any order hit, for strong and weak names.
 * 2. A strong name of two or more words hits a subject that holds all of its
 *    words ("SADDAM HUSSEIN AL TIKRITI JUNIOR").
 * 3. A subject of two or more words hits a strong name that holds all of
 *    them: a payment often carries only the first name and the surname
 *    ("VLADIMIR PUTIN" against "VLADIMIR VLADIMIROVICH PUTIN").
 * 4. A strong name at least 85% alike to the subject hits, with the words
 *    sorted on both sides.
 *
 * A one-word listed name only hits the same single word, so a common word
 * does not hit everyone. Weak names (strong="false") only hit through rule 1.
 */
final class SanctionsNameMatcher
{
    public const float SIMILAR = 0.85;

    private const int MIN_FUZZY_LENGTH = 4;

    private const float MAX_LENGTH_DIFFERENCE = 0.15;

    public function matches(string $subject, string $listed, bool $strong): bool
    {
        $subjectWords = self::words($subject);
        $listedWords = self::words($listed);
        if ($subjectWords === [] || $listedWords === []) {
            return false;
        }

        sort($subjectWords);
        sort($listedWords);
        if ($subjectWords === $listedWords) {
            return true;
        }

        if (! $strong) {
            return false;
        }

        if (count($listedWords) >= 2 && array_diff($listedWords, $subjectWords) === []) {
            return true;
        }

        if (count($subjectWords) >= 2 && array_diff($subjectWords, $listedWords) === []) {
            return true;
        }

        return self::similar(implode(' ', $subjectWords), implode(' ', $listedWords));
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
     * @return list<string>
     */
    private static function words(string $name): array
    {
        return array_values(array_filter(explode(' ', $name), static fn (string $word): bool => $word !== ''));
    }
}

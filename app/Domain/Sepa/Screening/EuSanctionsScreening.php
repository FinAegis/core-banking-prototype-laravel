<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

use App\Domain\Sepa\Contracts\SepaScreening;
use App\Domain\Sepa\Models\SepaSanctionsList;
use App\Domain\Sepa\Models\SepaSanctionsName;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Screens the other party of a SEPA payment against the EU consolidated
 * sanctions list that sepa:sanctions-import keeps up to date.
 *
 * It fails closed: with no active list, with a list not checked for
 * sepa.screening.eu.max_age_hours, or with a name that has no letters, the
 * answer is "unavailable", so ScreeningGate stops the payment.
 */
final class EuSanctionsScreening implements SepaScreening
{
    public const string LIST_NAME = 'EU consolidated sanctions list';

    private const int CACHE_SECONDS = 86400;

    public function __construct(private readonly SanctionsNameMatcher $matcher)
    {
    }

    public function screen(ScreeningSubject $subject): ScreeningResult
    {
        $list = SepaSanctionsList::active(SepaSanctionsList::SOURCE_EU);
        $maxAge = max(1, (int) config('sepa.screening.eu.max_age_hours', 25));
        if ($list === null || $list->checked_at === null || $list->checked_at->lt(now()->subHours($maxAge))) {
            // Every SEPA payment stops now; tell the operator once an hour.
            if (Cache::add('sepa:sanctions:eu:unavailable-logged', true, 3600)) {
                Log::critical('SEPA: screening is unavailable because the EU sanctions list is missing or was not checked for too long, so every SEPA payment stops. Run php artisan sepa:sanctions-import.', [
                    'last_checked'  => $list?->checked_at?->toDateTimeString(),
                    'max_age_hours' => $maxAge,
                ]);
            }

            return ScreeningResult::unavailable();
        }

        $name = SanctionsNameNormaliser::normalise($subject->name);
        if ($name === '') {
            return ScreeningResult::unavailable();
        }

        $names = $this->names($list->id, $list->global_file_id);
        foreach ($this->candidates($name, $names) as $i) {
            [$listed, $strong, $label, $person, $birthDates, $entityKey] = $names['rows'][$i];
            $cleared = in_array($entityKey, $subject->clearedKeys, true);
            if ($cleared || ($person && SanctionsBirthDates::excludes($birthDates, $subject->birthDate))) {
                continue;
            }
            if ($this->matcher->matches($name, $listed, $strong, $person)) {
                return ScreeningResult::hit(self::LIST_NAME, $label, $entityKey);
            }
        }

        // The payment purpose text (legal review of 2026-12-18, point M9).
        // A birth date says nothing about a name in the text, and an
        // operator's clearance of the payee's name does not cover it: each
        // text is decided on its own.
        $text = SanctionsNameNormaliser::normalise((string) $subject->remittanceInfo);
        if ($text !== '') {
            $words = explode(' ', $text);
            foreach ($this->candidates($text, $names) as $i) {
                [$listed, $strong, $label, $person, , $entityKey] = $names['rows'][$i];
                if (SanctionsNameMatcher::inText($words, $listed, $strong, $person)) {
                    return ScreeningResult::hit(self::LIST_NAME, $label, $entityKey, 'remittance');
                }
            }
        }

        return ScreeningResult::clear();
    }

    /**
     * The listed names that share at least one word with the subject, or a
     * word close to one of its words, in list order. Every matching rule
     * needs such a word, so the other names cannot hit. The test for "close"
     * is looser than SanctionsNameMatcher::alike(), so the 85% rule still
     * sees names whose words are each a little different. Words are also
     * compared by their keys (stem without a Lithuanian ending, then the
     * transliteration key), so PUTINAS finds PUTIN and LAWROW finds LAVROV.
     *
     * @param array{rows: list<array{0: string, 1: bool, 2: string, 3: bool, 4: ?string, 5: string}>, index: array<string, list<int>>, keys: array<string, list<int>>, lengths: array{index: array<int, list<string>>, keys: array<int, list<string>>}} $names
     *
     * @return list<int>
     */
    private function candidates(string $name, array $names): array
    {
        $found = [];
        foreach (array_unique(explode(' ', $name)) as $word) {
            if ($word === '') {
                continue;
            }
            $key = SanctionsNameMatcher::key($word);
            foreach ([[$word, 'index'], [$key, 'keys']] as [$needle, $kind]) {
                foreach ($names[$kind][$needle] ?? [] as $row) {
                    $found[$row] = true;
                }

                // Close words differ by two letters at most in length, so
                // only those lengths are read. Words without letters (dates,
                // invoice numbers) are found only when they are equal.
                $length = strlen($needle);
                if ($length < 3 || ! preg_match('/[A-Z]/', $needle)) {
                    continue;
                }
                for ($other = $length - 2; $other <= $length + 2; $other++) {
                    foreach ($names['lengths'][$kind][$other] ?? [] as $listedWord) {
                        if ($listedWord === $needle || ! self::close($needle, $listedWord, $length)) {
                            continue;
                        }
                        foreach ($names[$kind][$listedWord] as $row) {
                            $found[$row] = true;
                        }
                    }
                }
            }
        }

        $candidates = array_keys($found);
        sort($candidates);

        return $candidates;
    }

    private static function close(string $word, string $listedWord, int $length): bool
    {
        $other = strlen($listedWord);
        if ($length < 3 || $other < 3 || abs($length - $other) > 2) {
            return false;
        }

        return levenshtein($word, $listedWord) <= (min($length, $other) >= 8 ? 2 : 1);
    }

    /**
     * The active list's names, a word index and a key index, and the words
     * of each index by length, cached per list.
     *
     * @return array{rows: list<array{0: string, 1: bool, 2: string, 3: bool, 4: ?string, 5: string}>, index: array<string, list<int>>, keys: array<string, list<int>>, lengths: array{index: array<int, list<string>>, keys: array<int, list<string>>}}
     */
    private function names(int $listId, string $globalFileId): array
    {
        /** @var array{rows: list<array{0: string, 1: bool, 2: string, 3: bool, 4: ?string, 5: string}>, index: array<string, list<int>>, keys: array<string, list<int>>, lengths: array{index: array<int, list<string>>, keys: array<int, list<string>>}} $names */
        $names = Cache::remember("sepa:sanctions:eu:v4:{$listId}:{$globalFileId}", self::CACHE_SECONDS, function () use ($listId): array {
            $rows = [];
            $index = [];
            $keys = [];
            SepaSanctionsName::query()
                ->where('list_id', $listId)
                ->select(['id', 'entity_id', 'normalised', 'strong', 'whole_name', 'eu_reference', 'subject_type', 'birth_dates'])
                ->toBase()
                ->lazyById(5000)
                ->each(function (object $row) use (&$rows, &$index, &$keys): void {
                    $reference = (string) ($row->eu_reference ?? '');
                    $normalised = (string) $row->normalised;
                    $position = count($rows);
                    $rows[] = [
                        $normalised,
                        (bool) $row->strong,
                        $reference !== '' ? "{$row->whole_name} ({$reference})" : (string) $row->whole_name,
                        $row->subject_type !== 'enterprise',
                        $row->birth_dates !== null ? (string) $row->birth_dates : null,
                        'eu:' . $row->entity_id,
                    ];
                    foreach (array_unique(explode(' ', $normalised)) as $word) {
                        if ($word !== '') {
                            $index[$word][] = $position;
                            $keys[SanctionsNameMatcher::key($word)][] = $position;
                        }
                    }
                });

            $lengths = ['index' => [], 'keys' => []];
            foreach (['index' => $index, 'keys' => $keys] as $kind => $words) {
                foreach (array_keys($words) as $word) {
                    $lengths[$kind][strlen((string) $word)][] = (string) $word;
                }
            }

            return ['rows' => $rows, 'index' => $index, 'keys' => $keys, 'lengths' => $lengths];
        });

        return $names;
    }
}

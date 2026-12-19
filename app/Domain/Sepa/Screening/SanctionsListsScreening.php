<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

use App\Domain\Sepa\Contracts\SepaScreening;
use App\Domain\Sepa\Models\SepaSanctionsList;
use App\Domain\Sepa\Models\SepaSanctionsName;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Screens the other party of a SEPA payment, or a customer, against the
 * imported sanctions lists that sepa:sanctions-import keeps up to date: the
 * European Union list, the United Nations Security Council list and the list
 * of the Financial Crime Investigation Service, as sepa.screening.lists says
 * (legal review of 2026-12-18, point M5).
 *
 * A hit on any list that is fresh is a hit. Otherwise it fails closed: with
 * no list configured, with a list that is unknown, missing or not checked
 * for its max_age_hours, or with a name that has no letters, the answer is
 * "unavailable", so ScreeningGate stops the payment.
 */
final class SanctionsListsScreening implements SepaScreening
{
    private const int CACHE_SECONDS = 86400;

    public function __construct(private readonly SanctionsNameMatcher $matcher)
    {
    }

    public function screen(ScreeningSubject $subject): ScreeningResult
    {
        $name = SanctionsNameNormaliser::normalise($subject->name);
        if ($name === '') {
            return ScreeningResult::unavailable();
        }
        $text = SanctionsNameNormaliser::normalise((string) $subject->remittanceInfo);

        $lists = SanctionsListSources::configured();
        $missing = $lists === [] ? ['none'] : [];
        foreach ($lists as $list) {
            $active = SanctionsListSources::fresh($list);
            if ($active === null) {
                $missing[] = $list;

                continue;
            }

            $hit = $this->search($subject, $name, $text, SanctionsListSources::LISTS[$list], $this->names($list, $active->id, $active->global_file_id));
            if ($hit !== null) {
                return $hit;
            }
        }

        if ($missing !== []) {
            foreach ($missing as $list) {
                // Every SEPA payment stops now; tell the operator once an hour.
                if (Cache::add("sepa:sanctions:{$list}:unavailable-logged", true, 3600)) {
                    Log::critical('SEPA: screening is unavailable because a sanctions list is missing or was not checked for too long, so every SEPA payment stops. Run php artisan sepa:sanctions-import.', [
                        'list'          => $list,
                        'last_checked'  => isset(SanctionsListSources::LISTS[$list]) ? SepaSanctionsList::active(SanctionsListSources::LISTS[$list]['source'])?->checked_at?->toDateTimeString() : null,
                        'max_age_hours' => SanctionsListSources::maxAgeHours($list),
                    ]);
                }
            }

            return ScreeningResult::unavailable();
        }

        return ScreeningResult::clear();
    }

    /**
     * @param array{source: string, prefix: string, name: string, title: string} $list
     * @param array{rows: list<array{0: string, 1: bool, 2: string, 3: bool, 4: ?string, 5: string}>, index: array<string, list<int>>, keys: array<string, list<int>>, lengths: array{index: array<int, list<string>>, keys: array<int, list<string>>}} $names
     */
    private function search(ScreeningSubject $subject, string $name, string $text, array $list, array $names): ?ScreeningResult
    {
        foreach ($this->candidates($name, $names) as $i) {
            [$listed, $strong, $label, $person, $birthDates, $entityKey] = $names['rows'][$i];
            $cleared = in_array($entityKey, $subject->clearedKeys, true);
            if ($cleared || ($person && SanctionsBirthDates::excludes($birthDates, $subject->birthDate))) {
                continue;
            }
            if ($this->matcher->matches($name, $listed, $strong, $person)) {
                return ScreeningResult::hit($list['name'], $label, $entityKey);
            }
        }

        // The payment purpose text (legal review of 2026-12-18, point M9).
        // A birth date says nothing about a name in the text, and an
        // operator's clearance of the payee's name does not cover it: each
        // text is decided on its own.
        if ($text !== '') {
            $words = explode(' ', $text);
            foreach ($this->candidates($text, $names) as $i) {
                [$listed, $strong, $label, $person, , $entityKey] = $names['rows'][$i];
                if (SanctionsNameMatcher::inText($words, $listed, $strong, $person)) {
                    return ScreeningResult::hit($list['name'], $label, $entityKey, 'remittance');
                }
            }
        }

        return null;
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
     * The names of the active version of a list, a word index and a key
     * index, and the words of each index by length, cached per version.
     *
     * @return array{rows: list<array{0: string, 1: bool, 2: string, 3: bool, 4: ?string, 5: string}>, index: array<string, list<int>>, keys: array<string, list<int>>, lengths: array{index: array<int, list<string>>, keys: array<int, list<string>>}}
     */
    private function names(string $list, int $listId, string $globalFileId): array
    {
        $prefix = SanctionsListSources::LISTS[$list]['prefix'];

        /** @var array{rows: list<array{0: string, 1: bool, 2: string, 3: bool, 4: ?string, 5: string}>, index: array<string, list<int>>, keys: array<string, list<int>>, lengths: array{index: array<int, list<string>>, keys: array<int, list<string>>}} $names */
        $names = Cache::remember("sepa:sanctions:{$list}:v4:{$listId}:{$globalFileId}", self::CACHE_SECONDS, function () use ($listId, $prefix): array {
            $rows = [];
            $index = [];
            $keys = [];
            SepaSanctionsName::query()
                ->where('list_id', $listId)
                ->select(['id', 'entity_id', 'normalised', 'strong', 'whole_name', 'eu_reference', 'subject_type', 'birth_dates'])
                ->toBase()
                ->lazyById(5000)
                ->each(function (object $row) use (&$rows, &$index, &$keys, $prefix): void {
                    $reference = (string) ($row->eu_reference ?? '');
                    $normalised = (string) $row->normalised;
                    $position = count($rows);
                    $rows[] = [
                        $normalised,
                        (bool) $row->strong,
                        $reference !== '' ? "{$row->whole_name} ({$reference})" : (string) $row->whole_name,
                        $row->subject_type !== 'enterprise',
                        $row->birth_dates !== null ? (string) $row->birth_dates : null,
                        $prefix . $row->entity_id,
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

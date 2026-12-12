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
        $maxAge = max(1, (int) config('sepa.screening.eu.max_age_hours', 48));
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
        foreach ($this->candidates($name, $names['index']) as $i) {
            [$listed, $strong, $label, $person, $birthDates, $entityKey] = $names['rows'][$i];
            $cleared = in_array($entityKey, $subject->clearedKeys, true);
            if ($cleared || ($person && SanctionsBirthDates::excludes($birthDates, $subject->birthDate))) {
                continue;
            }
            if ($this->matcher->matches($name, $listed, $strong, $person)) {
                return ScreeningResult::hit(self::LIST_NAME, $label, $entityKey);
            }
        }

        return ScreeningResult::clear();
    }

    /**
     * The listed names that share at least one word with the subject, or a
     * word close to one of its words, in list order. Every matching rule
     * needs such a word, so the other names cannot hit. The test for "close"
     * is looser than SanctionsNameMatcher::alike(), so the 85% rule still
     * sees names whose words are each a little different.
     *
     * @param array<string, list<int>> $index
     *
     * @return list<int>
     */
    private function candidates(string $name, array $index): array
    {
        $found = [];
        foreach (array_unique(explode(' ', $name)) as $word) {
            if ($word === '') {
                continue;
            }
            $length = strlen($word);
            foreach ($index as $listedWord => $rows) {
                $listedWord = (string) $listedWord;
                if ($listedWord !== $word && ! self::close($word, $listedWord, $length)) {
                    continue;
                }
                foreach ($rows as $row) {
                    $found[$row] = true;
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
     * The active list's names and a word index, cached per list.
     *
     * @return array{rows: list<array{0: string, 1: bool, 2: string, 3: bool, 4: ?string, 5: string}>, index: array<string, list<int>>}
     */
    private function names(int $listId, string $globalFileId): array
    {
        /** @var array{rows: list<array{0: string, 1: bool, 2: string, 3: bool, 4: ?string, 5: string}>, index: array<string, list<int>>} $names */
        $names = Cache::remember("sepa:sanctions:eu:v2:{$listId}:{$globalFileId}", self::CACHE_SECONDS, function () use ($listId): array {
            $rows = [];
            $index = [];
            SepaSanctionsName::query()
                ->where('list_id', $listId)
                ->select(['id', 'entity_id', 'normalised', 'strong', 'whole_name', 'eu_reference', 'subject_type', 'birth_dates'])
                ->toBase()
                ->lazyById(5000)
                ->each(function (object $row) use (&$rows, &$index): void {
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
                        }
                    }
                });

            return ['rows' => $rows, 'index' => $index];
        });

        return $names;
    }
}

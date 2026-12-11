<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

use App\Domain\Sepa\Contracts\SepaScreening;
use App\Domain\Sepa\Models\SepaSanctionsList;
use App\Domain\Sepa\Models\SepaSanctionsName;
use Illuminate\Support\Facades\Cache;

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
            return ScreeningResult::unavailable();
        }

        $name = SanctionsNameNormaliser::normalise($subject->name);
        if ($name === '') {
            return ScreeningResult::unavailable();
        }

        foreach ($this->names($list->id) as [$listed, $strong, $label]) {
            if ($this->matcher->matches($name, $listed, $strong)) {
                return ScreeningResult::hit(self::LIST_NAME, $label);
            }
        }

        return ScreeningResult::clear();
    }

    /**
     * @return list<array{0: string, 1: bool, 2: string}>
     */
    private function names(int $listId): array
    {
        /** @var list<array{0: string, 1: bool, 2: string}> $names */
        $names = Cache::remember("sepa:sanctions:eu:{$listId}", self::CACHE_SECONDS, function () use ($listId): array {
            $names = [];
            SepaSanctionsName::query()
                ->where('list_id', $listId)
                ->orderBy('id')
                ->select(['id', 'normalised', 'strong', 'whole_name', 'eu_reference'])
                ->toBase()
                ->lazyById(5000)
                ->each(function (object $row) use (&$names): void {
                    $reference = (string) ($row->eu_reference ?? '');
                    $names[] = [
                        (string) $row->normalised,
                        (bool) $row->strong,
                        $reference !== '' ? "{$row->whole_name} ({$reference})" : (string) $row->whole_name,
                    ];
                });

            return $names;
        });

        return $names;
    }
}

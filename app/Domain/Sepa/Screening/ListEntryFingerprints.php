<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

use App\Domain\Sepa\Models\SepaSanctionsList;
use App\Domain\Sepa\Models\SepaSanctionsName;

/**
 * A fingerprint of one list entry as it stands now (legal review of
 * 2026-12-18, point M7). It covers the entry's type and reference, its
 * names and aliases as screening compares them (with whether each one hits
 * on its own), its birth dates and the date of its last amendment, so any
 * of these changing changes it. A correction of letter case or accents
 * alone does not. A clearance keeps the fingerprint of the version that hit
 * and is suspended when the entry's fingerprint changes.
 */
final class ListEntryFingerprints
{
    /** @var array<int, bool> whether a list has amendment dates, by list id */
    private array $dated = [];

    /**
     * Whether the list has the amendment dates of its entries. A list
     * imported before they were kept has none; it gives no fingerprints, so
     * that the first list with dates is not taken for a change of every
     * entry. The importer reads such a list again (EuSanctionsListImporter).
     */
    public static function listHasAmendmentDates(int $listId): bool
    {
        return SepaSanctionsName::query()->where('list_id', $listId)->whereNotNull('amended_on')->exists();
    }

    /**
     * The fingerprint of the entry, or null when the entry is not on the
     * list now (nothing can hit it then).
     */
    public function for(string $entityKey): ?string
    {
        $imported = SanctionsListSources::forEntityKey($entityKey);
        if ($imported !== null) {
            return $this->imported(SanctionsListSources::LISTS[$imported[0]]['source'], $imported[1]);
        }

        if (str_starts_with($entityKey, ManualDesignations::KEY_PREFIX)) {
            return ManualDesignations::fingerprint(substr($entityKey, strlen(ManualDesignations::KEY_PREFIX)));
        }

        if (str_starts_with($entityKey, 'simulated:')) {
            $name = substr($entityKey, strlen('simulated:'));
            foreach ((array) config('sepa.screening.simulated_names', []) as $entry) {
                if (SimulatedSepaScreening::normalise((string) $entry) === $name) {
                    return hash('sha256', 'simulated|' . $name);
                }
            }
        }

        return null;
    }

    private function imported(string $source, string $entityId): ?string
    {
        $list = SepaSanctionsList::active($source);
        if ($list === null) {
            return null;
        }

        $this->dated[$list->id] ??= self::listHasAmendmentDates($list->id);
        if (! $this->dated[$list->id]) {
            return null;
        }

        $rows = SepaSanctionsName::query()->where('list_id', $list->id)->where('entity_id', $entityId)->get();
        if ($rows->isEmpty()) {
            return null;
        }

        $names = $rows->map(fn (SepaSanctionsName $row): string => $row->normalised . ($row->strong ? '|strong' : '|weak'))->unique()->sort()->values()->all();
        $birthDates = $rows->pluck('birth_dates')->filter()->map(fn ($dates): string => (string) $dates)->unique()->sort()->values()->all();
        $amended = $rows->pluck('amended_on')->filter()->map(fn ($date): string => $date->toDateString())->unique()->sort()->values()->all();
        $first = $rows->firstOrFail();

        return hash('sha256', (string) json_encode([
            'type'        => $first->subject_type,
            'reference'   => $first->eu_reference,
            'names'       => $names,
            'birth_dates' => $birthDates,
            'amended_on'  => $amended,
        ]));
    }
}

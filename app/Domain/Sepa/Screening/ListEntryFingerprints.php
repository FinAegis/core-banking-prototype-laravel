<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

use App\Domain\Sepa\Models\SepaSanctionsList;
use App\Domain\Sepa\Models\SepaSanctionsName;

/**
 * A fingerprint of one list entry as it stands now (legal review of
 * 2026-12-18, point M7). It covers the entry's type and reference, its
 * names and aliases, its birth dates and the date of its last amendment, so
 * any of these changing changes it. A clearance keeps the fingerprint it was
 * made against and is suspended when the entry's fingerprint changes.
 */
final class ListEntryFingerprints
{
    /**
     * The fingerprint of the entry, or null when the entry is not on the
     * list now (nothing can hit it then).
     */
    public function for(string $entityKey): ?string
    {
        if (str_starts_with($entityKey, 'eu:')) {
            return $this->eu(substr($entityKey, 3));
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

    private function eu(string $entityId): ?string
    {
        $list = SepaSanctionsList::active(SepaSanctionsList::SOURCE_EU);
        if ($list === null) {
            return null;
        }

        $rows = SepaSanctionsName::query()->where('list_id', $list->id)->where('entity_id', $entityId)->get();
        if ($rows->isEmpty()) {
            return null;
        }

        $names = $rows->pluck('whole_name')->map(fn ($name): string => (string) $name)->unique()->sort()->values()->all();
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

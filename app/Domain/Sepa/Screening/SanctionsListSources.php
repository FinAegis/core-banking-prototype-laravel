<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

use App\Domain\Sepa\Models\SepaSanctionsList;

/**
 * The imported sanctions lists (legal review of 2026-12-18, point M5): what
 * each is called, where its versions are kept and how its entries are keyed.
 * sepa.screening.lists says which of them the "eu" provider screens against.
 */
final class SanctionsListSources
{
    /**
     * @var array<string, array{source: string, prefix: string, name: string, title: string}>
     */
    public const array LISTS = [
        'eu' => [
            'source' => SepaSanctionsList::SOURCE_EU,
            'prefix' => 'eu:',
            'name'   => 'EU consolidated sanctions list',
            'title'  => 'European Union sanctions list',
        ],
        'un' => [
            'source' => SepaSanctionsList::SOURCE_UN,
            'prefix' => 'un:',
            'name'   => 'United Nations Security Council consolidated list',
            'title'  => 'United Nations sanctions list',
        ],
        'lt' => [
            'source' => SepaSanctionsList::SOURCE_LT,
            'prefix' => 'lt:',
            'name'   => 'Financial Crime Investigation Service list of companies controlled by sanctioned persons',
            'title'  => 'list of the Financial Crime Investigation Service',
        ],
    ];

    /**
     * The configured list names, as written (an unknown one stays, so that
     * screening fails closed on it).
     *
     * @return list<string>
     */
    public static function configured(): array
    {
        return array_values(array_unique(array_map('strval', (array) config('sepa.screening.lists', ['eu']))));
    }

    public static function maxAgeHours(string $list): int
    {
        return max(1, (int) config("sepa.screening.{$list}.max_age_hours", 25));
    }

    /**
     * The active version of the list, or null when the list is unknown,
     * was never imported or was not checked within its maximum age.
     */
    public static function fresh(string $list): ?SepaSanctionsList
    {
        if (! isset(self::LISTS[$list])) {
            return null;
        }
        $active = SepaSanctionsList::active(self::LISTS[$list]['source']);
        if ($active === null || $active->checked_at === null || $active->checked_at->lt(now()->subHours(self::maxAgeHours($list)))) {
            return null;
        }

        return $active;
    }

    /**
     * The list an entry key belongs to, with the entry id, or null for a key
     * of no imported list.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function forEntityKey(string $entityKey): ?array
    {
        foreach (self::LISTS as $list => $details) {
            if (str_starts_with($entityKey, $details['prefix'])) {
                return [$list, substr($entityKey, strlen($details['prefix']))];
            }
        }

        return null;
    }
}

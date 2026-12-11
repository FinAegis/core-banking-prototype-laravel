<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

use Illuminate\Support\Str;

/**
 * Brings a name to the form both sides of a sanctions check are compared in:
 * Latin letters (other scripts are transliterated), upper case, no
 * punctuation, and without legal-form words and titles.
 */
final class SanctionsNameNormaliser
{
    private const array DROPPED = [
        'LTD', 'LLC', 'LLP', 'INC', 'CORP', 'CO', 'UAB', 'AB', 'GMBH', 'AG', 'SA', 'SAS', 'SRL', 'BV', 'NV', 'PLC',
        'JSC', 'OJSC', 'CJSC', 'PJSC', 'OOO', 'OAO', 'ZAO', 'PAO', 'TOO', 'MR', 'MRS', 'MS', 'DR',
    ];

    public static function normalise(string $name): string
    {
        $plain = preg_replace('/[^A-Z0-9]+/', ' ', strtoupper(Str::ascii($name))) ?? '';
        $words = array_filter(
            explode(' ', $plain),
            static fn (string $word): bool => $word !== '' && ! in_array($word, self::DROPPED, true),
        );

        return implode(' ', $words);
    }
}

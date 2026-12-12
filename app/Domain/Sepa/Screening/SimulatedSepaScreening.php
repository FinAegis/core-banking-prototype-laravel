<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

use App\Domain\Sepa\Contracts\SepaScreening;
use Illuminate\Support\Str;

/**
 * A made-up list for the demo and tests (sepa.screening.simulated_names). It
 * screens nobody for real; ops:verify-env fails it in production.
 *
 * A name is a hit when, after normalising, it equals a listed name or holds
 * it as whole words ("Mr. Sanctioned Person" hits "SANCTIONED PERSON";
 * "Person Sanctionedson" does not).
 */
final class SimulatedSepaScreening implements SepaScreening
{
    public function screen(ScreeningSubject $subject): ScreeningResult
    {
        $name = ' ' . self::normalise($subject->name) . ' ';

        /** @var array<int, string> $listed */
        $listed = (array) config('sepa.screening.simulated_names', []);
        foreach ($listed as $entry) {
            $normal = self::normalise((string) $entry);
            if ($normal !== '' && str_contains($name, ' ' . $normal . ' ') && ! in_array('simulated:' . $normal, $subject->clearedKeys, true)) {
                return ScreeningResult::hit('simulated', (string) $entry, 'simulated:' . $normal);
            }
        }

        return ScreeningResult::clear();
    }

    private static function normalise(string $name): string
    {
        $ascii = strtoupper(Str::ascii($name));
        $words = preg_replace('/[^A-Z0-9]+/', ' ', $ascii) ?? '';

        return trim(preg_replace('/\s+/', ' ', $words) ?? '');
    }
}

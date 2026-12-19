<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

use App\Domain\Sepa\Contracts\SepaScreening;

/**
 * Screens the designations entered by hand on top of any provider (legal
 * review of 2026-12-18, point M6). They are checked first, so a name on an
 * entry hits even while the European Union list is too old to use, and a
 * customer stays on the entry until it is retired, instead of moving to a
 * new case at whatever hour the European Union list carries it. Any other
 * name gets the provider's answer, so a list that is too old still stops
 * payments.
 */
final class ManualDesignationScreening implements SepaScreening
{
    public function __construct(
        private readonly SepaScreening $inner,
        private readonly ManualDesignations $designations,
        private readonly SanctionsNameMatcher $matcher,
    ) {
    }

    public function screen(ScreeningSubject $subject): ScreeningResult
    {
        return $this->manual($subject) ?? $this->inner->screen($subject);
    }

    private function manual(ScreeningSubject $subject): ?ScreeningResult
    {
        $rows = $this->designations->rows();
        if ($rows === []) {
            return null;
        }

        $name = SanctionsNameNormaliser::normalise($subject->name);
        if ($name !== '') {
            foreach ($rows as [$listed, $strong, $label, $person, $birthDates, $entityKey]) {
                if (in_array($entityKey, $subject->clearedKeys, true) || ($person && SanctionsBirthDates::excludes($birthDates, $subject->birthDate))) {
                    continue;
                }
                if ($this->matcher->matches($name, $listed, $strong, $person)) {
                    return ScreeningResult::hit(ManualDesignations::LIST_NAME, $label, $entityKey);
                }
            }
        }

        // The payment purpose text, as for the European Union list.
        $text = SanctionsNameNormaliser::normalise((string) $subject->remittanceInfo);
        if ($text !== '') {
            $words = explode(' ', $text);
            foreach ($rows as [$listed, $strong, $label, $person, , $entityKey]) {
                if (SanctionsNameMatcher::inText($words, $listed, $strong, $person)) {
                    return ScreeningResult::hit(ManualDesignations::LIST_NAME, $label, $entityKey, 'remittance');
                }
            }
        }

        return null;
    }
}

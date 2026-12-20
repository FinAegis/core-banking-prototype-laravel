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
 *
 * The Annex XIX entities come last (point S3). Their hit refuses money,
 * while an asset freeze keeps it, and sending money back to a listed person
 * would make it available to them. So any asset freeze hit wins: a ban is
 * named only when no other entry hits and the provider lists answer clear.
 * While they cannot answer, the answer stays "unavailable", so the payment
 * waits or is refused as for any outage.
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
        $manual = $this->manual($subject, bans: false);
        if ($manual !== null) {
            return $manual;
        }

        // A ban counts only once the freeze lists have answered clear. While
        // they cannot answer, the subject stays unavailable: a ban hit would
        // let the payment reach an operator, or go back to the payer,
        // without the freeze lists' answer, and a name on both lists must be
        // frozen. The gate turns an error of the lists into "unavailable".
        $result = $this->inner->screen($subject);
        if ($result->outcome !== ScreeningResult::CLEAR) {
            return $result;
        }

        return $this->manual($subject, bans: true) ?? $result;
    }

    private function manual(ScreeningSubject $subject, bool $bans): ?ScreeningResult
    {
        $rows = array_values(array_filter(
            $this->designations->rows(),
            fn (array $row): bool => ManualDesignations::isTransactionBan($row[6]) === $bans,
        ));
        if ($rows === []) {
            return null;
        }

        $name = SanctionsNameNormaliser::normalise($subject->name);
        if ($name !== '') {
            foreach ($rows as [$listed, $strong, $label, $person, $birthDates, $entityKey, $listName]) {
                if (in_array($entityKey, $subject->clearedKeys, true) || ($person && SanctionsBirthDates::excludes($birthDates, $subject->birthDate))) {
                    continue;
                }
                if ($this->matcher->matches($name, $listed, $strong, $person)) {
                    return ScreeningResult::hit($listName, $label, $entityKey);
                }
            }
        }

        // The payment purpose text, as for the European Union list.
        $text = SanctionsNameNormaliser::normalise((string) $subject->remittanceInfo);
        if ($text !== '') {
            $words = explode(' ', $text);
            foreach ($rows as [$listed, $strong, $label, $person, , $entityKey, $listName]) {
                if (SanctionsNameMatcher::inText($words, $listed, $strong, $person)) {
                    return ScreeningResult::hit($listName, $label, $entityKey, 'remittance');
                }
            }
        }

        return null;
    }
}

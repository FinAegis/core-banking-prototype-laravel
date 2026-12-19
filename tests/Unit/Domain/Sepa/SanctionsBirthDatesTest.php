<?php

declare(strict_types=1);

use App\Domain\Sepa\Screening\SanctionsBirthDates;

/*
 * A listed person whose birth dates rule out the subject's is not a hit.
 * Only a known date on both sides can rule anything out.
 */

it('rules out a different full date and keeps the same one', function (): void {
    expect(SanctionsBirthDates::excludes('1970-05-14', '1970-05-15'))->toBeTrue()
        ->and(SanctionsBirthDates::excludes('1970-05-14', '1970-05-14'))->toBeFalse();
});

it('keeps any date in a listed year or month', function (): void {
    expect(SanctionsBirthDates::excludes('1971', '1971-12-31'))->toBeFalse()
        ->and(SanctionsBirthDates::excludes('1971', '1972-01-01'))->toBeTrue()
        ->and(SanctionsBirthDates::excludes('1985-03', '1985-03-09'))->toBeFalse()
        ->and(SanctionsBirthDates::excludes('1985-03', '1985-04-09'))->toBeTrue();
});

it('widens a circa date by one year either side', function (): void {
    expect(SanctionsBirthDates::excludes('~1980', '1979-01-01'))->toBeFalse()
        ->and(SanctionsBirthDates::excludes('~1980', '1981-12-31'))->toBeFalse()
        ->and(SanctionsBirthDates::excludes('~1980', '1982-01-01'))->toBeTrue()
        ->and(SanctionsBirthDates::excludes('~1970-05-14', '1971-02-02'))->toBeFalse();
});

it('keeps a year inside a range', function (): void {
    expect(SanctionsBirthDates::excludes('1990..1992', '1991-06-01'))->toBeFalse()
        ->and(SanctionsBirthDates::excludes('1990..1992', '1993-06-01'))->toBeTrue();
});

it('is kept when any one of several dates fits', function (): void {
    expect(SanctionsBirthDates::excludes('1970-05-14,1971', '1971-08-08'))->toBeFalse()
        ->and(SanctionsBirthDates::excludes('1970-05-14,1971', '1975-08-08'))->toBeTrue();
});

it('never rules out without a date on both sides', function (): void {
    expect(SanctionsBirthDates::excludes(null, '1970-05-14'))->toBeFalse()
        ->and(SanctionsBirthDates::excludes('', '1970-05-14'))->toBeFalse()
        ->and(SanctionsBirthDates::excludes('1970-05-14', null))->toBeFalse()
        ->and(SanctionsBirthDates::excludes('1970-05-14', 'not a date'))->toBeFalse()
        ->and(SanctionsBirthDates::excludes('garbage', '1970-05-14'))->toBeFalse();
});

it('rules nothing out with a birth date from another calendar', function (): void {
    $doc = new DOMDocument();
    $islamic = $doc->createElement('birthdate');
    $islamic->setAttribute('calendarType', 'ISLAMIC');
    $islamic->setAttribute('year', '1343');
    $gregorian = $doc->createElement('birthdate');
    $gregorian->setAttribute('calendarType', 'GREGORIAN');
    $gregorian->setAttribute('year', '1960');

    expect(SanctionsBirthDates::excludes(SanctionsBirthDates::fromElements([$islamic]), '1990-01-01'))->toBeFalse()
        ->and(SanctionsBirthDates::excludes(SanctionsBirthDates::fromElements([$gregorian, $islamic]), '1990-01-01'))->toBeFalse()
        ->and(SanctionsBirthDates::excludes(SanctionsBirthDates::fromElements([$gregorian]), '1990-01-01'))->toBeTrue();
});

it('writes the birth dates out in words', function (): void {
    expect(SanctionsBirthDates::describe('1966-07-01,~1968,1970..1972,~1980..1982,1985-03,?'))
        ->toBe('1 July 1966, about 1968, between 1970 and 1972, roughly between 1980 and 1982, March 1985 and a date that cannot be read')
        ->and(SanctionsBirthDates::describe('1966-07-01'))->toBe('1 July 1966')
        ->and(SanctionsBirthDates::describe('~1968,?'))->toBe('about 1968 and a date that cannot be read');
});

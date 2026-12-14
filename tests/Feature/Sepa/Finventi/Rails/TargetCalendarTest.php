<?php

declare(strict_types=1);

use App\Domain\Sepa\Finventi\Rails\TargetCalendar;
use Carbon\CarbonImmutable;

it('closes on weekends and the six TARGET holidays only', function (string $date, bool $open): void {
    expect(TargetCalendar::isBusinessDay(CarbonImmutable::parse($date)))->toBe($open);
})->with([
    'a Monday'                        => ['2026-12-14', true],
    'a Saturday'                      => ['2026-12-19', false],
    'New Year'                        => ['2027-01-01', false],
    'Good Friday 2027'                => ['2027-03-26', false],
    'Easter Monday 2027'              => ['2027-03-29', false],
    'Labour Day'                      => ['2027-05-01', false],
    'Christmas Day'                   => ['2026-12-25', false],
    'Boxing Day'                      => ['2026-12-26', false],
    'a national holiday in Lithuania' => ['2027-02-16', true],
]);

it('settles a collection on the next business day when it is made before the cut-off', function (): void {
    // 10:00 in Vilnius on Monday 14 December 2026 is before 11:15.
    $earliest = TargetCalendar::earliestCollectionDate(CarbonImmutable::parse('2026-12-14 10:00', 'Europe/Vilnius'));

    expect($earliest->format('Y-m-d'))->toBe('2026-12-15');
});

it('settles a collection one business day later when it is made after the cut-off', function (): void {
    $earliest = TargetCalendar::earliestCollectionDate(CarbonImmutable::parse('2026-12-14 11:16', 'Europe/Vilnius'));

    expect($earliest->format('Y-m-d'))->toBe('2026-12-16');
});

it('skips the Christmas holidays and the weekend', function (): void {
    // Thursday 24 December after the cut-off: 25, 26 and 27 are closed, 28
    // is the first business day, so the earliest settlement is the 29th.
    $earliest = TargetCalendar::earliestCollectionDate(CarbonImmutable::parse('2026-12-24 12:00', 'Europe/Vilnius'));

    expect($earliest->format('Y-m-d'))->toBe('2026-12-29');
});

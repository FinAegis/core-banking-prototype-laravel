<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Lithuanian working days, for the deadlines of reports to Lithuanian
 * authorities. A working day is a weekday that is not a public holiday under
 * Article 123 of the Labour Code: 1 January, 16 February, 11 March, Easter
 * Monday, 1 May, 24 June, 6 July, 15 August, 1 and 2 November, and 24, 25
 * and 26 December. Easter Sunday and the first Sundays of May and June are
 * holidays too, but always on a Sunday. Days are counted in Vilnius time.
 */
final class LithuanianCalendar
{
    public const string ZONE = 'Europe/Vilnius';

    private const array FIXED = ['01-01', '02-16', '03-11', '05-01', '06-24', '07-06', '08-15', '11-01', '11-02', '12-24', '12-25', '12-26'];

    public static function isWorkingDay(DateTimeInterface $date): bool
    {
        $day = CarbonImmutable::instance($date)->setTimezone(self::ZONE);
        if ($day->isWeekend() || in_array($day->format('m-d'), self::FIXED, true)) {
            return false;
        }

        return $day->format('Y-m-d') !== self::easterSunday((int) $day->format('Y'))->addDay()->format('Y-m-d');
    }

    /**
     * The end (23:59:59 Vilnius time) of the n-th working day after the day
     * of the moment, in UTC. The day of the moment itself does not count, as
     * in the law: a hold on Monday with two days is due at the end of
     * Wednesday.
     */
    public static function endOfWorkingDay(DateTimeInterface $from, int $days): CarbonImmutable
    {
        return self::workingDayAfter($from, $days)->setTime(23, 59, 59)->utc();
    }

    /**
     * 09:00 Vilnius time on the n-th working day after the day of the
     * moment, in UTC. With no days, the moment itself.
     */
    public static function morningOfWorkingDay(DateTimeInterface $from, int $days): CarbonImmutable
    {
        if ($days <= 0) {
            return CarbonImmutable::instance($from)->utc();
        }

        return self::workingDayAfter($from, $days)->setTime(9, 0)->utc();
    }

    private static function workingDayAfter(DateTimeInterface $from, int $days): CarbonImmutable
    {
        $day = CarbonImmutable::instance($from)->setTimezone(self::ZONE)->startOfDay();
        for ($counted = 0; $counted < max(0, $days);) {
            $day = $day->addDay();
            if (self::isWorkingDay($day)) {
                $counted++;
            }
        }

        return $day;
    }

    /**
     * Easter Sunday of the Gregorian calendar (the anonymous Gregorian
     * algorithm), so that no PHP calendar extension is needed.
     */
    private static function easterSunday(int $year): CarbonImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - ($c % 4)) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return new CarbonImmutable(sprintf('%04d-%02d-%02d 00:00:00', $year, $month, $day), self::ZONE);
    }
}

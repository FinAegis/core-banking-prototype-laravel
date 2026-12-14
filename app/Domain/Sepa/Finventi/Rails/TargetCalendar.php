<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi\Rails;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * The TARGET calendar that SEPA Direct Debit and T2 settle on. A business
 * day is any weekday except six fixed holidays: 1 January, Good Friday,
 * Easter Monday, 1 May, 25 December and 26 December. National holidays are
 * ordinary settlement days.
 */
final class TargetCalendar
{
    public static function isBusinessDay(DateTimeInterface $date): bool
    {
        $day = CarbonImmutable::instance($date)->startOfDay();
        if ($day->isWeekend()) {
            return false;
        }

        $monthDay = $day->format('m-d');
        if (in_array($monthDay, ['01-01', '05-01', '12-25', '12-26'], true)) {
            return false;
        }

        // Compared as dates, so that the time zone of $date does not matter.
        $easter = self::easterSunday((int) $day->format('Y'));
        $ymd = $day->format('Y-m-d');

        return $ymd !== $easter->subDays(2)->format('Y-m-d') && $ymd !== $easter->addDay()->format('Y-m-d');
    }

    public static function nextBusinessDay(DateTimeInterface $after): CarbonImmutable
    {
        $day = CarbonImmutable::instance($after)->startOfDay()->addDay();
        while (! self::isBusinessDay($day)) {
            $day = $day->addDay();
        }

        return $day;
    }

    /**
     * The earliest day a direct debit created at $now can settle: the next
     * business day when it is created before the cut-off on a business day,
     * otherwise the business day after that. Dates are in the cut-off's
     * time zone (Vilnius time, where Finventi counts it).
     */
    public static function earliestCollectionDate(DateTimeInterface $now): CarbonImmutable
    {
        $zone = (string) config('sepa.finventi.sdd.cutoff_timezone', 'Europe/Vilnius');
        $local = CarbonImmutable::instance($now)->setTimezone($zone);
        [$hour, $minute] = array_map('intval', explode(':', (string) config('sepa.finventi.sdd.cutoff', '11:15')) + [1 => '0']);

        $beforeCutoff = self::isBusinessDay($local) && $local->lessThan($local->setTime($hour, $minute));
        $first = self::nextBusinessDay($local);

        return $beforeCutoff ? $first : self::nextBusinessDay($first);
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
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return new CarbonImmutable(sprintf('%04d-%02d-%02d 00:00:00', $year, $month, $day), 'UTC');
    }
}

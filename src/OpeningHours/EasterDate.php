<?php

namespace Greendot\EshopBundle\OpeningHours;

/**
 * Own calculation, because easter_date() needs the calendar extension and fails outside 1970-2037 on some systems.
 */
final class EasterDate
{
    /** Gregorian Easter Sunday (the "anonymous" algorithm). */
    public static function sunday(int $year): \DateTimeImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $g = intdiv(8 * $b + 13, 25);
        $h = (19 * $a + $b - intdiv($b, 4) - $g + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
        $m = intdiv($a + 11 * $h + 19 * $l, 433);
        $month = intdiv($h + $l - 7 * $m + 90, 25);
        $day = ($h + $l - 7 * $m + 33 * $month + 19) % 32;

        return new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day));
    }
}

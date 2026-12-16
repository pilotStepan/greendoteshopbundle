<?php

namespace Greendot\EshopBundle\OpeningHours;

final class DayValidator
{
    /**
     * @return list<string> any of 'invalid_time', 'ends_before_start', 'overlap', each at most once
     */
    public static function errors(Day $day): array
    {
        $errors = [];
        foreach ($day->ranges as $range) {
            if (!self::isTime($range->from) || !self::isTime($range->to)) {
                $errors['invalid_time'] = true;
            } elseif ($range->to <= $range->from) {
                $errors['ends_before_start'] = true;
            }
        }

        if ($errors === []) {
            $ranges = $day->ranges;
            usort($ranges, static fn (TimeRange $a, TimeRange $b): int => $a->from <=> $b->from);
            $end = '';
            foreach ($ranges as $range) {
                if ($range->from < $end) {
                    $errors['overlap'] = true;
                }
                $end = max($end, $range->to);
            }
        }

        return array_keys($errors);
    }

    private static function isTime(string $time): bool
    {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $time) === 1;
    }
}

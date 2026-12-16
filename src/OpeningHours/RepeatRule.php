<?php

namespace Greendot\EshopBundle\OpeningHours;

/**
 * Says on which days an exception starts. Times and timezones of the given dates are ignored.
 */
final readonly class RepeatRule
{
    public const LAST_WEEK = -1;

    public function __construct(
        public RepeatType $type,
        public \DateTimeImmutable $startDate,
        public ?int $everyMonths = null,
        public ?int $weekOrdinal = null,
        public ?int $weekday = null,
        public ?int $easterOffset = null,
    ) {}

    /**
     * @return list<\DateTimeImmutable> both ends included, ascending
     */
    public function startsBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $from = max($from->format('Y-m-d'), $this->startDate->format('Y-m-d'));
        $to = $to->format('Y-m-d');

        $starts = [];
        foreach ($this->candidates($from, $to) as $date) {
            $day = $date->format('Y-m-d');
            if ($day >= $from && $day <= $to) {
                $starts[] = $date;
            }
        }

        return $starts;
    }

    /** @return iterable<\DateTimeImmutable> ascending, may reach outside the interval */
    private function candidates(string $from, string $to): iterable
    {
        return match ($this->type) {
            RepeatType::Once => [$this->startDate],
            RepeatType::Easter => $this->easterDates((int) substr($from, 0, 4), (int) substr($to, 0, 4)),
            RepeatType::FixedDate, RepeatType::WeekdayInMonth => $this->monthlyDates($from, $to),
        };
    }

    /** @return iterable<\DateTimeImmutable> */
    private function easterDates(int $firstYear, int $lastYear): iterable
    {
        // an offset can move the date into the neighbouring year
        for ($year = $firstYear - 1; $year <= $lastYear + 1; ++$year) {
            yield EasterDate::sunday($year)->modify(sprintf('%+d days', $this->easterOffset ?? 0));
        }
    }

    /** @return iterable<\DateTimeImmutable> */
    private function monthlyDates(string $from, string $to): iterable
    {
        $step = max(1, $this->everyMonths ?? 12);
        $anchor = self::monthIndex($this->startDate->format('Y-m-d'));
        $first = $anchor + intdiv(max(0, self::monthIndex($from) - $anchor), $step) * $step;

        for ($month = $first; $month <= self::monthIndex($to); $month += $step) {
            $firstDay = new \DateTimeImmutable(sprintf('%04d-%02d-01', intdiv($month, 12), $month % 12 + 1));
            yield $this->type === RepeatType::FixedDate ? $this->sameDayIn($firstDay) : $this->weekdayIn($firstDay);
        }
    }

    private function sameDayIn(\DateTimeImmutable $firstDay): \DateTimeImmutable
    {
        $day = min((int) $this->startDate->format('j'), (int) $firstDay->format('t'));

        return $firstDay->modify(sprintf('+%d days', $day - 1));
    }

    private function weekdayIn(\DateTimeImmutable $firstDay): \DateTimeImmutable
    {
        $weekday = $this->weekday ?? 1;
        if ($this->weekOrdinal === self::LAST_WEEK) {
            $lastDay = $firstDay->modify('last day of this month');

            return $lastDay->modify(sprintf('-%d days', ((int) $lastDay->format('N') - $weekday + 7) % 7));
        }
        $offset = ($weekday - (int) $firstDay->format('N') + 7) % 7 + 7 * (($this->weekOrdinal ?? 1) - 1);

        return $firstDay->modify(sprintf('+%d days', $offset));
    }

    /** Months since year 0, so months can be counted across years. */
    private static function monthIndex(string $date): int
    {
        return (int) substr($date, 0, 4) * 12 + (int) substr($date, 5, 2) - 1;
    }
}

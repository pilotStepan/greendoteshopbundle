<?php

namespace Greendot\EshopBundle\OpeningHours;

/**
 * Final opening hours of a category. Dates are compared as Y-m-d, so pass them in the timezone of the category.
 */
final readonly class OpeningHoursCalculator
{
    private const MAX_ANNOUNCEMENT_OVERLAP = 366;

    /** @var list<Schedule> by validFrom */
    private array $schedules;

    /** @var list<ExceptionRule> the one that wins first */
    private array $exceptions;

    /**
     * @param list<Schedule>      $schedules
     * @param list<ExceptionRule> $exceptions
     */
    public function __construct(array $schedules, array $exceptions)
    {
        usort($schedules, static fn (Schedule $a, Schedule $b): int => self::key($a->validFrom) <=> self::key($b->validFrom));
        usort($exceptions, static fn (ExceptionRule $a, ExceptionRule $b): int => [
            $a->rule->type !== RepeatType::Once, $a->lengthDays, $b->id,
        ] <=> [
            $b->rule->type !== RepeatType::Once, $b->lengthDays, $a->id,
        ]);
        $this->schedules = $schedules;
        $this->exceptions = $exceptions;
    }

    public function scheduleOn(\DateTimeImmutable $date): ?Schedule
    {
        $current = null;
        foreach ($this->schedules as $schedule) {
            if (self::key($schedule->validFrom) <= self::key($date)) {
                $current = $schedule;
            }
        }

        return $current;
    }

    public function nextSchedule(\DateTimeImmutable $date): ?Schedule
    {
        foreach ($this->schedules as $schedule) {
            if (self::key($schedule->validFrom) > self::key($date)) {
                return $schedule;
            }
        }

        return null;
    }

    /** Null when the category has no opening hours on that date. */
    public function day(\DateTimeImmutable $date): ?ResolvedDay
    {
        $schedule = $this->scheduleOn($date);
        if ($schedule === null) {
            return null;
        }

        $exception = $this->exceptionOn($date);
        if ($exception !== null) {
            return new ResolvedDay($date, $exception->day->ranges, $exception->day->isClosed(), $exception->name, $exception->id);
        }
        $day = $schedule->weekday((int) $date->format('N'));

        return new ResolvedDay($date, $day->ranges, $day->isClosed(), $day->note, null);
    }

    /**
     * Exceptions that apply within $days days from $from, with their real first and last day even outside that window.
     *
     * @return list<Announcement>
     */
    public function announcements(\DateTimeImmutable $from, int $days): array
    {
        $announcements = [];
        $date = $from;
        $windowEnd = self::key($from->modify(sprintf('+%d days', max(0, $days - 1))));
        while (self::key($date) <= $windowEnd) {
            $exception = $this->announcedOn($date);
            if ($exception === null) {
                $date = $date->modify('+1 day');
                continue;
            }
            $first = $announcements === [] ? $this->edge($exception, $date, '-1 day') : $date;
            $last = $this->edge($exception, $date, '+1 day');
            $announcements[] = new Announcement($exception->id, $exception->name, $first, $last, $exception->day);
            $date = $last->modify('+1 day');
        }

        return $announcements;
    }

    public function isOpenAt(\DateTimeImmutable $moment): bool
    {
        $time = $moment->format('H:i');
        foreach ($this->day($moment)->ranges ?? [] as $range) {
            if (!$range->closed && $range->from <= $time && $time < $range->to) {
                return true;
            }
        }

        return false;
    }

    private function exceptionOn(\DateTimeImmutable $date): ?ExceptionRule
    {
        foreach ($this->exceptions as $exception) {
            if ($exception->covers($date)) {
                return $exception;
            }
        }

        return null;
    }

    private function announcedOn(\DateTimeImmutable $date): ?ExceptionRule
    {
        return $this->scheduleOn($date) === null ? null : $this->exceptionOn($date);
    }

    /** The last day in one direction on which $exception still applies. */
    private function edge(ExceptionRule $exception, \DateTimeImmutable $date, string $step): \DateTimeImmutable
    {
        for ($i = 0; $i < self::MAX_ANNOUNCEMENT_OVERLAP; ++$i) {
            $next = $date->modify($step);
            if ($this->announcedOn($next)?->id !== $exception->id) {
                break;
            }
            $date = $next;
        }

        return $date;
    }

    private static function key(\DateTimeImmutable $date): string
    {
        return $date->format('Y-m-d');
    }
}

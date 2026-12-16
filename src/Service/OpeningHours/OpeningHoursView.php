<?php

namespace Greendot\EshopBundle\Service\OpeningHours;

use Greendot\EshopBundle\OpeningHours\Announcement;
use Greendot\EshopBundle\OpeningHours\Day;
use Greendot\EshopBundle\OpeningHours\OpeningHoursCalculator;
use Greendot\EshopBundle\OpeningHours\ResolvedDay;
use Greendot\EshopBundle\OpeningHours\Schedule;

/**
 * What a template needs to print the opening hours of one category. Exists only when a schedule is already valid today.
 */
final readonly class OpeningHoursView
{
    /** Midnight in the server timezone, because twig's |date converts to it and would otherwise print the day before. */
    private \DateTimeImmutable $today;

    /** @param \DateTimeImmutable $now in the timezone of the category */
    public function __construct(
        private OpeningHoursCalculator $calculator,
        private Schedule $current,
        private \DateTimeImmutable $now,
    ) {
        $this->today = new \DateTimeImmutable($now->format('Y-m-d'));
    }

    /** @return array<int, Day> usual hours without exceptions, 1 (Monday) to 7 (Sunday) */
    public function usualWeek(): array
    {
        $week = [];
        for ($weekday = 1; $weekday <= 7; ++$weekday) {
            $week[$weekday] = $this->current->weekday($weekday);
        }

        return $week;
    }

    public function usualNote(): ?string
    {
        return $this->current->note;
    }

    public function today(): ResolvedDay
    {
        return $this->days(1)[0];
    }

    /** @return list<ResolvedDay> final hours from today on */
    public function days(int $count): array
    {
        $days = [];
        for ($i = 0; $i < $count; ++$i) {
            $day = $this->calculator->day($this->today->modify("+$i days"));
            if ($day !== null) {
                $days[] = $day;
            }
        }

        return $days;
    }

    public function isOpenNow(): bool
    {
        return $this->calculator->isOpenAt($this->now);
    }

    /** @return list<Announcement> */
    public function upcoming(int $days = 30): array
    {
        return $this->calculator->announcements($this->today, $days);
    }

    /** The next planned change of the usual hours. */
    public function planned(): ?Schedule
    {
        return $this->calculator->nextSchedule($this->today);
    }
}

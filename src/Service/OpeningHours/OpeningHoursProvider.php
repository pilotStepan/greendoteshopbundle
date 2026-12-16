<?php

namespace Greendot\EshopBundle\Service\OpeningHours;

use Greendot\EshopBundle\Entity\Project\Category;
use Greendot\EshopBundle\Entity\Project\OpeningHoursException;
use Greendot\EshopBundle\Entity\Project\OpeningHoursInterval;
use Greendot\EshopBundle\Entity\Project\OpeningHoursVersion;
use Greendot\EshopBundle\OpeningHours\Day;
use Greendot\EshopBundle\OpeningHours\ExceptionRule;
use Greendot\EshopBundle\OpeningHours\OpeningHoursCalculator;
use Greendot\EshopBundle\OpeningHours\RepeatRule;
use Greendot\EshopBundle\OpeningHours\Schedule;
use Greendot\EshopBundle\OpeningHours\TimeRange;
use Greendot\EshopBundle\Repository\Project\OpeningHoursExceptionRepository;
use Greendot\EshopBundle\Repository\Project\OpeningHoursVersionRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class OpeningHoursProvider
{
    public function __construct(
        private readonly OpeningHoursVersionRepository $versions,
        private readonly OpeningHoursExceptionRepository $exceptions,
        #[Autowire(param: 'greendot_eshop.opening_hours.timezone')]
        private readonly string $timezone,
    ) {}

    /** Null when the category has no opening hours valid today. */
    public function forCategory(Category $category, ?\DateTimeImmutable $now = null): ?OpeningHoursView
    {
        $id = $category->getId();
        if ($id === null) {
            return null;
        }
        $now = ($now ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone($this->timezone));

        $calculator = new OpeningHoursCalculator(
            array_map(self::schedule(...), $this->versions->findForCategory($id)),
            array_map(self::exceptionRule(...), $this->exceptions->findForCategory($id)),
        );
        $current = $calculator->scheduleOn($now);

        return $current === null ? null : new OpeningHoursView($calculator, $current, $now);
    }

    private static function schedule(OpeningHoursVersion $version): Schedule
    {
        $byWeekday = [];
        foreach ($version->getIntervals() as $interval) {
            $byWeekday[(int) $interval->getWeekday()][] = $interval;
        }

        return new Schedule($version->getValidFrom(), array_map(self::day(...), $byWeekday), self::text($version->getNote()));
    }

    private static function exceptionRule(OpeningHoursException $exception): ExceptionRule
    {
        return new ExceptionRule(
            (int) $exception->getId(),
            $exception->getName(),
            new RepeatRule(
                $exception->getRepeatType(),
                $exception->getStartDate(),
                $exception->getEveryMonths(),
                $exception->getWeekOrdinal(),
                $exception->getWeekday(),
                $exception->getEasterOffset(),
            ),
            $exception->getLengthDays(),
            self::day($exception->getIntervals()->toArray()),
        );
    }

    /** @param array<OpeningHoursInterval> $intervals */
    private static function day(array $intervals): Day
    {
        $ranges = [];
        $note = null;
        foreach ($intervals as $interval) {
            $from = $interval->getStartsAt();
            $to = $interval->getEndsAt();
            if ($from === null || $to === null) {
                $note = self::text($interval->getNote());
                continue;
            }
            $ranges[] = new TimeRange($from->format('H:i'), $to->format('H:i'), $interval->isClosed(), self::text($interval->getNote()));
        }
        usort($ranges, static fn (TimeRange $a, TimeRange $b): int => $a->from <=> $b->from);

        return new Day($ranges, $note);
    }

    private static function text(?string $text): ?string
    {
        return $text === null || trim($text) === '' ? null : $text;
    }
}

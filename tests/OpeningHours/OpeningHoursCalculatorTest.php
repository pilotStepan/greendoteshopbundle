<?php

namespace Greendot\EshopBundle\Tests\OpeningHours;

use Greendot\EshopBundle\OpeningHours\Announcement;
use Greendot\EshopBundle\OpeningHours\Day;
use Greendot\EshopBundle\OpeningHours\ExceptionRule;
use Greendot\EshopBundle\OpeningHours\OpeningHoursCalculator;
use Greendot\EshopBundle\OpeningHours\RepeatRule;
use Greendot\EshopBundle\OpeningHours\RepeatType;
use Greendot\EshopBundle\OpeningHours\Schedule;
use Greendot\EshopBundle\OpeningHours\TimeRange;
use PHPUnit\Framework\TestCase;

class OpeningHoursCalculatorTest extends TestCase
{
    public function testAnnouncementGroupsDaysAndKeepsTheRealStart(): void
    {
        $christmas = new ExceptionRule(
            2, 'Vánoce', new RepeatRule(RepeatType::FixedDate, self::date('2026-12-24'), 12), 9, new Day(),
        );

        $announcements = $this->calculator([$christmas])->announcements(self::date('2026-12-28'), 30);

        self::assertSame([[2, 'Vánoce', '2026-12-24', '2027-01-01']], self::summary($announcements));
    }

    public function testMovedInventoryIsNotAnnouncedOnTheOldDate(): void
    {
        $inventory = new ExceptionRule(
            4, 'Inventura', new RepeatRule(RepeatType::WeekdayInMonth, self::date('2027-03-01'), 3, -1, 5), 1, new Day(),
        );
        $oldDate = self::oneTime(11, 'Otevřeno', '2027-03-26', new Day([new TimeRange('08:00', '14:00')]));
        $newDate = self::oneTime(12, 'Inventura', '2027-04-02', new Day());

        $announcements = $this->calculator([$inventory, $oldDate, $newDate])->announcements(self::date('2027-03-20'), 30);

        self::assertSame([
            [11, 'Otevřeno', '2027-03-26', '2027-03-26'],
            [12, 'Inventura', '2027-04-02', '2027-04-02'],
        ], self::summary($announcements));
    }

    public function testNoAnnouncementsBeforeTheFirstSchedule(): void
    {
        $outage = self::oneTime(1, 'Odstávka', '2025-12-01', new Day());

        self::assertSame([], $this->calculator([$outage])->announcements(self::date('2025-12-01'), 5));
    }

    public function testExceptionNameIsTheNoteOfTheDay(): void
    {
        $day = $this->calculator([self::oneTime(1, 'Odstávka elektřiny', '2026-12-21', new Day())])->day(self::date('2026-12-21'));

        self::assertSame('Odstávka elektřiny', $day?->note);
        self::assertSame(1, $day->exceptionId);
    }

    public function testWeekdayNoteIsKept(): void
    {
        $day = $this->calculator([])->day(self::date('2026-12-14'));

        self::assertSame('jen po domluvě', $day?->note);
        self::assertNull($day->exceptionId);
    }

    public function testClosedRangeDoesNotCountAsOpen(): void
    {
        $calculator = $this->calculator([]);

        self::assertFalse($calculator->isOpenAt(self::date('2026-12-14 05:59')));
        self::assertTrue($calculator->isOpenAt(self::date('2026-12-14 06:00')));
        self::assertTrue($calculator->isOpenAt(self::date('2026-12-14 11:59')));
        self::assertFalse($calculator->isOpenAt(self::date('2026-12-14 12:00')));
        self::assertTrue($calculator->isOpenAt(self::date('2026-12-14 12:30')));
        self::assertFalse($calculator->isOpenAt(self::date('2026-12-14 16:00')));
    }

    public function testNextSchedule(): void
    {
        $calculator = new OpeningHoursCalculator([
            new Schedule(self::date('2027-01-01'), []),
            new Schedule(self::date('2026-01-01'), []),
        ], []);

        self::assertSame('2027-01-01', $calculator->nextSchedule(self::date('2026-11-10'))?->validFrom->format('Y-m-d'));
        self::assertNull($calculator->nextSchedule(self::date('2027-01-01')));
    }

    /** @param list<ExceptionRule> $exceptions */
    private function calculator(array $exceptions): OpeningHoursCalculator
    {
        $monday = new Day([
            new TimeRange('06:00', '12:00', note: 'první směna'),
            new TimeRange('12:00', '12:30', closed: true, note: 'polední pauza'),
            new TimeRange('12:30', '16:00', note: 'druhá směna'),
        ], 'jen po domluvě');

        return new OpeningHoursCalculator([new Schedule(self::date('2026-01-01'), [1 => $monday])], $exceptions);
    }

    private static function oneTime(int $id, string $name, string $date, Day $day): ExceptionRule
    {
        return new ExceptionRule($id, $name, new RepeatRule(RepeatType::Once, self::date($date)), 1, $day);
    }

    private static function date(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date);
    }

    /**
     * @param list<Announcement> $announcements
     *
     * @return list<array{int, string, string, string}>
     */
    private static function summary(array $announcements): array
    {
        return array_map(static fn (Announcement $a): array => [
            $a->exceptionId, $a->name, $a->from->format('Y-m-d'), $a->to->format('Y-m-d'),
        ], $announcements);
    }
}

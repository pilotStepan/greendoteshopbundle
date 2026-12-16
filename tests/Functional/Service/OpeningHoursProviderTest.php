<?php

namespace Greendot\EshopBundle\Tests\Functional\Service;

use Greendot\EshopBundle\Entity\Project\Category;
use Greendot\EshopBundle\Entity\Project\OpeningHoursException;
use Greendot\EshopBundle\Entity\Project\OpeningHoursInterval;
use Greendot\EshopBundle\Entity\Project\OpeningHoursVersion;
use Greendot\EshopBundle\OpeningHours\RepeatType;
use Greendot\EshopBundle\OpeningHours\TimeRange;
use Greendot\EshopBundle\Service\OpeningHours\OpeningHoursProvider;
use Greendot\EshopBundle\Service\OpeningHours\OpeningHoursView;
use Greendot\EshopBundle\Tests\App\ApiTestCase;
use Greendot\EshopBundle\Tests\App\Factory\CategoryFactory;

class OpeningHoursProviderTest extends ApiTestCase
{
    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->category = CategoryFactory::createOne()->_real();
    }

    public function testReturnsNullWithoutHours(): void
    {
        self::assertNull($this->view('2026-12-14 10:00'));
    }

    public function testReturnsNullWhileTheOnlyVersionIsInTheFuture(): void
    {
        $this->version('2027-01-01', $this->interval('08:00', '16:00'));

        self::assertNull($this->view('2026-12-14 10:00'));
    }

    public function testUsesPragueDateWhenTheServerRunsInUtc(): void
    {
        $this->version('2027-01-01', $this->interval('08:00', '16:00'));

        $view = $this->view('2026-12-31 23:30 UTC');

        self::assertSame('2027-01-01', $view?->today()->date->format('Y-m-d'));
    }

    public function testDatesSurviveTwigsConversionToTheServerTimezone(): void
    {
        $this->version('2027-01-01', $this->interval('08:00', '16:00'));

        $date = $this->view('2026-12-31 23:30 UTC')?->today()->date;

        // what twig's |date does by default
        self::assertSame('2027-01-01', $date?->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d'));
    }

    public function testOpenNowUsesPragueTime(): void
    {
        $this->version('2026-01-01', $this->interval('08:00', '16:00'));

        self::assertTrue($this->view('2026-12-14 07:30 UTC')?->isOpenNow());
        self::assertFalse($this->view('2026-12-14 15:30 UTC')?->isOpenNow());
    }

    public function testPlannedReturnsTheNextVersion(): void
    {
        $this->version('2026-01-01', $this->interval('08:00', '16:00'));
        $this->version('2027-01-01', $this->interval('10:30', '16:00'), $this->interval('07:30', '10:00'));

        $view = $this->view('2026-11-10 10:00');

        self::assertSame('2027-01-01', $view?->planned()?->validFrom->format('Y-m-d'));
        self::assertSame(['07:30', '10:30'], self::starts($view->planned()->weekday(1)->ranges));
        self::assertSame(['08:00'], self::starts($view->usualWeek()[1]->ranges));
        self::assertNull($this->view('2027-01-01 10:00')?->planned());
    }

    public function testRowWithoutTimesBecomesTheDayNote(): void
    {
        $this->version(
            '2026-01-01',
            (new OpeningHoursInterval())->setWeekday(1)->setNote('jen po domluvě'),
            $this->interval('08:00', '16:00')->setNote('první směna'),
        );

        $monday = $this->view('2026-12-14 10:00')?->usualWeek()[1];

        self::assertSame('jen po domluvě', $monday?->note);
        self::assertCount(1, $monday->ranges);
        self::assertSame('první směna', $monday->ranges[0]->note);
    }

    public function testUsualWeekAlwaysHasSevenDays(): void
    {
        $this->version('2026-01-01', $this->interval('08:00', '16:00'))->setNote('mimo tuto dobu po domluvě');

        $view = $this->view('2026-12-14 10:00');

        self::assertSame([1, 2, 3, 4, 5, 6, 7], array_keys($view?->usualWeek() ?? []));
        self::assertTrue($view?->usualWeek()[7]->isClosed());
        self::assertSame('mimo tuto dobu po domluvě', $view->usualNote());
    }

    public function testExceptionAppliesAndIsAnnounced(): void
    {
        $this->version('2026-01-01', $this->interval('08:00', '16:00'));
        $this->getEntityManager()->persist((new OpeningHoursException())
            ->setName('Odstávka elektřiny')
            ->setRepeatType(RepeatType::Once)
            ->setStartDate(new \DateTimeImmutable('2026-12-21'))
            ->addCategory($this->category));

        $view = $this->view('2026-12-20 10:00');

        $days = $view?->days(3) ?? [];
        self::assertSame(['2026-12-20', '2026-12-21', '2026-12-22'], array_map(static fn ($day) => $day->date->format('Y-m-d'), $days));
        self::assertTrue($days[1]->closed);
        self::assertSame('Odstávka elektřiny', $days[1]->note);
        self::assertSame(['Odstávka elektřiny'], array_map(static fn ($a) => $a->name, $view?->upcoming() ?? []));
    }

    private function view(string $now): ?OpeningHoursView
    {
        $em = $this->getEntityManager();
        $em->flush();
        $em->clear();
        $provider = new OpeningHoursProvider(
            $em->getRepository(OpeningHoursVersion::class),
            $em->getRepository(OpeningHoursException::class),
            'Europe/Prague',
        );

        return $provider->forCategory($this->category, new \DateTimeImmutable($now, new \DateTimeZone('Europe/Prague')));
    }

    private function version(string $validFrom, OpeningHoursInterval ...$intervals): OpeningHoursVersion
    {
        $version = (new OpeningHoursVersion())->setCategory($this->category)->setValidFrom(new \DateTimeImmutable($validFrom));
        foreach ($intervals as $interval) {
            $version->addInterval($interval);
        }
        $this->getEntityManager()->persist($version);

        return $version;
    }

    private function interval(string $from, string $to): OpeningHoursInterval
    {
        return (new OpeningHoursInterval())
            ->setWeekday(1)
            ->setStartsAt(new \DateTimeImmutable($from))
            ->setEndsAt(new \DateTimeImmutable($to));
    }

    /**
     * @param list<TimeRange> $ranges
     *
     * @return list<string>
     */
    private static function starts(array $ranges): array
    {
        return array_map(static fn (TimeRange $range): string => $range->from, $ranges);
    }
}

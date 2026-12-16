<?php

namespace Greendot\EshopBundle\Tests\Functional\Repository;

use Gedmo\Translatable\Entity\Translation;
use Gedmo\Translatable\TranslatableListener;
use Greendot\EshopBundle\Entity\Project\Category;
use Greendot\EshopBundle\Entity\Project\OpeningHoursException;
use Greendot\EshopBundle\Entity\Project\OpeningHoursInterval;
use Greendot\EshopBundle\Entity\Project\OpeningHoursVersion;
use Greendot\EshopBundle\OpeningHours\RepeatType;
use Greendot\EshopBundle\Repository\Project\OpeningHoursExceptionRepository;
use Greendot\EshopBundle\Repository\Project\OpeningHoursVersionRepository;
use Greendot\EshopBundle\Tests\App\ApiTestCase;
use Greendot\EshopBundle\Tests\App\Factory\CategoryFactory;

class OpeningHoursRepositoryTest extends ApiTestCase
{
    public function testLoadsOnlyTheHoursOfTheCategory(): void
    {
        $prague = $this->category();
        $brno = $this->category();
        $later = $this->version($prague, '2027-01-01');
        $sooner = $this->version($prague, '2026-01-01');
        $this->version($brno, '2026-01-01');
        $this->flushAndClear();

        $versions = $this->versions()->findForCategory((int) $prague->getId());

        self::assertSame([$sooner->getId(), $later->getId()], array_map(static fn (OpeningHoursVersion $v) => $v->getId(), $versions));
        $interval = $versions[0]->getIntervals()->first();
        self::assertInstanceOf(OpeningHoursInterval::class, $interval);
        self::assertSame(1, $interval->getWeekday());
        self::assertSame('08:00', $interval->getStartsAt()?->format('H:i'));
        self::assertSame('16:00', $interval->getEndsAt()?->format('H:i'));
        self::assertFalse($interval->isClosed());
    }

    public function testSharedExceptionIsFoundForEachOfItsCategories(): void
    {
        $prague = $this->category();
        $brno = $this->category();
        $plzen = $this->category();
        $exception = $this->exception($prague, $brno);
        $this->flushAndClear();

        foreach ([$prague, $brno] as $category) {
            $found = $this->exceptions()->findForCategory((int) $category->getId());
            self::assertSame([$exception->getId()], array_map(static fn (OpeningHoursException $e) => $e->getId(), $found));
        }
        self::assertSame([], $this->exceptions()->findForCategory((int) $plzen->getId()));
    }

    public function testDeletingACategoryKeepsTheExceptionForTheOthers(): void
    {
        $prague = $this->category();
        $brno = $this->category();
        $this->version($prague, '2026-01-01');
        $this->exception($prague, $brno);
        $this->flushAndClear();
        $connection = $this->getEntityManager()->getConnection();

        $connection->delete('p_category', ['id' => $prague->getId()]);

        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM opening_hours_version'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM opening_hours_interval WHERE version_id IS NOT NULL'));
        self::assertCount(1, $this->exceptions()->findForCategory((int) $brno->getId()));
    }

    public function testNotesAreLoadedInTheRequestedLocale(): void
    {
        $category = $this->category();
        $version = $this->version($category, '2026-01-01');
        $this->getEntityManager()->flush();
        $interval = $version->getIntervals()->first();
        self::assertInstanceOf(OpeningHoursInterval::class, $interval);
        $translations = $this->getEntityManager()->getRepository(Translation::class);
        $translations->translate($interval, 'note', 'en', 'first shift');
        $this->flushAndClear();

        $listener = self::getContainer()->get(TranslatableListener::class);
        $listener->setTranslatableLocale('en');
        try {
            $loaded = $this->versions()->findForCategory((int) $category->getId())[0]->getIntervals()->first();
        } finally {
            $listener->setTranslatableLocale('cs');
        }

        self::assertInstanceOf(OpeningHoursInterval::class, $loaded);
        self::assertSame('first shift', $loaded->getNote());
    }

    private function category(): Category
    {
        return CategoryFactory::createOne()->_real();
    }

    private function version(Category $category, string $validFrom): OpeningHoursVersion
    {
        $version = (new OpeningHoursVersion())
            ->setCategory($category)
            ->setValidFrom(new \DateTimeImmutable($validFrom))
            ->addInterval((new OpeningHoursInterval())
                ->setWeekday(1)
                ->setStartsAt(new \DateTimeImmutable('08:00'))
                ->setEndsAt(new \DateTimeImmutable('16:00'))
                ->setNote('první směna'));
        $this->getEntityManager()->persist($version);

        return $version;
    }

    private function exception(Category ...$categories): OpeningHoursException
    {
        $exception = (new OpeningHoursException())
            ->setName('Inventura')
            ->setRepeatType(RepeatType::WeekdayInMonth)
            ->setStartDate(new \DateTimeImmutable('2027-03-01'))
            ->setEveryMonths(3)
            ->setWeekOrdinal(-1)
            ->setWeekday(5)
            ->addInterval((new OpeningHoursInterval())->setNote('celý den'));
        foreach ($categories as $category) {
            $exception->addCategory($category);
        }
        $this->getEntityManager()->persist($exception);

        return $exception;
    }

    private function flushAndClear(): void
    {
        $this->getEntityManager()->flush();
        $this->getEntityManager()->clear();
    }

    private function versions(): OpeningHoursVersionRepository
    {
        return $this->getEntityManager()->getRepository(OpeningHoursVersion::class);
    }

    private function exceptions(): OpeningHoursExceptionRepository
    {
        return $this->getEntityManager()->getRepository(OpeningHoursException::class);
    }
}

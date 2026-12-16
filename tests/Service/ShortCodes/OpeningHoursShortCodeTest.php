<?php

namespace Greendot\EshopBundle\Tests\Service\ShortCodes;

use Greendot\EshopBundle\Entity\Project\Category;
use Greendot\EshopBundle\OpeningHours\Day;
use Greendot\EshopBundle\OpeningHours\ExceptionRule;
use Greendot\EshopBundle\OpeningHours\OpeningHoursCalculator;
use Greendot\EshopBundle\OpeningHours\RepeatRule;
use Greendot\EshopBundle\OpeningHours\RepeatType;
use Greendot\EshopBundle\OpeningHours\Schedule;
use Greendot\EshopBundle\OpeningHours\TimeRange;
use Greendot\EshopBundle\Repository\Project\CategoryRepository;
use Greendot\EshopBundle\Service\OpeningHours\OpeningHoursProvider;
use Greendot\EshopBundle\Service\OpeningHours\OpeningHoursView;
use Greendot\EshopBundle\Service\ShortCodes\OpeningHours;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

class OpeningHoursShortCodeTest extends TestCase
{
    /** @var array<int, Category> */
    private array $categories = [];

    /** @var \SplObjectStorage<Category, OpeningHoursView> */
    private \SplObjectStorage $views;

    protected function setUp(): void
    {
        $this->categories = [];
        $this->views = new \SplObjectStorage();
    }

    public function testReplacesTheShortCodeWithTheCurrentCategory(): void
    {
        $category = $this->category('<p>před</p>@@OPENING-HOURS@@<p>po</p>', $this->view([1 => new Day([new TimeRange('08:00', '16:00')])]));

        $html = $this->render($category);

        self::assertStringStartsWith('<p>před</p>', $html);
        self::assertStringEndsWith('<p>po</p>', $html);
        self::assertStringContainsString('08:00', $html);
        self::assertStringNotContainsString('@@', $html);
    }

    public function testUsesTheCategoryFromTheId(): void
    {
        $this->categories[45] = $this->category('', $this->view([1 => new Day([new TimeRange('09:15', '13:00')])]));
        $page = $this->category('@@OPENING-HOURS:45@@', $this->view([1 => new Day([new TimeRange('08:00', '16:00')])]));

        $html = $this->render($page);

        self::assertStringContainsString('09:15', $html);
        self::assertStringNotContainsString('08:00', $html);
    }

    public function testLeadingZeroInTheIdDoesNotFallBackToTheCurrentCategory(): void
    {
        $this->categories[45] = $this->category('', $this->view([1 => new Day([new TimeRange('09:15', '13:00')])]));
        $page = $this->category('@@OPENING-HOURS:045@@', $this->view([1 => new Day([new TimeRange('08:00', '16:00')])]));

        $html = $this->render($page);

        self::assertStringContainsString('09:15', $html);
        self::assertStringNotContainsString('08:00', $html);
    }

    public function testRendersNothingForUnknownOrInactiveCategory(): void
    {
        $this->categories[46] = $this->category('', $this->view([1 => new Day([new TimeRange('08:00', '16:00')])]))->setIsActive(false);
        $page = $this->category('<p>a</p>@@OPENING-HOURS:999@@<p>b</p>@@OPENING-HOURS:46@@<p>c</p>', null);

        self::assertSame('<p>a</p><p>b</p><p>c</p>', $this->render($page));
    }

    public function testRendersNothingWithoutHours(): void
    {
        self::assertSame('<p>a</p>', $this->render($this->category('<p>a</p>@@OPENING-HOURS@@', null)));
    }

    public function testNotesAreEscaped(): void
    {
        $view = $this->view([1 => new Day([new TimeRange('08:00', '16:00', note: '<b>směna</b>')], 'A & B')]);

        $html = $this->render($this->category('@@OPENING-HOURS@@', $view));

        self::assertStringContainsString('&lt;b&gt;směna&lt;/b&gt;', $html);
        self::assertStringContainsString('A &amp; B', $html);
        self::assertStringNotContainsString('<b>', $html);
    }

    public function testClosedRangeAndClosedDayAreMarked(): void
    {
        $view = $this->view([1 => new Day([
            new TimeRange('06:00', '12:00'),
            new TimeRange('12:00', '12:30', closed: true, note: 'polední pauza'),
        ])]);

        $html = $this->render($this->category('@@OPENING-HOURS@@', $view));

        self::assertSame(1, substr_count($html, 'opening-hours__range--closed'));
        self::assertStringContainsString('polední pauza', $html);
        self::assertSame(6, substr_count($html, 'opening-hours__closed'), 'the other six days are closed');
    }

    public function testUpcomingExceptionIsListedWithItsDates(): void
    {
        $christmas = new ExceptionRule(
            2, 'Vánoce', new RepeatRule(RepeatType::FixedDate, new \DateTimeImmutable('2026-12-24'), 12), 9, new Day(),
        );

        $html = $this->render($this->category('@@OPENING-HOURS@@', $this->view([], [$christmas])));

        self::assertMatchesRegularExpression('~Vánoce.*24\. 12\. 2026.*1\. 1\. 2027~s', $html);
    }

    private function render(Category $category): string
    {
        $provider = $this->createStub(OpeningHoursProvider::class);
        $provider->method('forCategory')->willReturnCallback(
            fn (Category $category): ?OpeningHoursView => $this->views->contains($category) ? $this->views[$category] : null,
        );
        $repository = $this->createStub(CategoryRepository::class);
        $repository->method('find')->willReturnCallback(fn (int $id): ?Category => $this->categories[$id] ?? null);

        $loader = new FilesystemLoader();
        $loader->addPath(dirname(__DIR__, 3) . '/templates', 'GreendotEshop');
        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addExtension(new TranslationExtension());

        (new OpeningHours($twig, $provider, $repository))->replaceField($category, 'html');

        return (string) $category->getHtml();
    }

    private function category(string $html, ?OpeningHoursView $view): Category
    {
        $category = (new Category())->setHtml($html)->setIsActive(true);
        if ($view !== null) {
            $this->views[$category] = $view;
        }

        return $category;
    }

    /**
     * @param array<int, Day>     $weekdays
     * @param list<ExceptionRule> $exceptions
     */
    private function view(array $weekdays, array $exceptions = []): OpeningHoursView
    {
        $schedule = new Schedule(new \DateTimeImmutable('2026-01-01'), $weekdays);

        return new OpeningHoursView(
            new OpeningHoursCalculator([$schedule], $exceptions),
            $schedule,
            new \DateTimeImmutable('2026-12-14 10:00'),
        );
    }
}

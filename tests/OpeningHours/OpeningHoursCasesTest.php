<?php

namespace Greendot\EshopBundle\Tests\OpeningHours;

use Greendot\EshopBundle\OpeningHours\Day;
use Greendot\EshopBundle\OpeningHours\DayValidator;
use Greendot\EshopBundle\OpeningHours\EasterDate;
use Greendot\EshopBundle\OpeningHours\ExceptionRule;
use Greendot\EshopBundle\OpeningHours\OpeningHoursCalculator;
use Greendot\EshopBundle\OpeningHours\RepeatRule;
use Greendot\EshopBundle\OpeningHours\RepeatType;
use Greendot\EshopBundle\OpeningHours\Schedule;
use Greendot\EshopBundle\OpeningHours\TimeRange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs cases.json. The CMS has its own implementation and an identical copy of that file, so the two can't drift apart
 * unnoticed. Copy the file there after every change.
 */
class OpeningHoursCasesTest extends TestCase
{
    /**
     * @param list<string>                                    $schedules
     * @param list<string>                                    $exceptions
     * @param list<array{string, string, bool}>|null $expected
     */
    #[DataProvider('days')]
    public function testDay(array $schedules, array $exceptions, string $date, ?array $expected): void
    {
        $calculator = new OpeningHoursCalculator(
            array_map(self::schedule(...), $schedules),
            array_map(self::exception(...), $exceptions),
        );

        $day = $calculator->day(new \DateTimeImmutable($date));

        if ($expected === null) {
            self::assertNull($day);

            return;
        }
        self::assertNotNull($day);
        self::assertSame($expected, array_map(
            static fn (TimeRange $range): array => [$range->from, $range->to, $range->closed],
            $day->ranges,
        ));
        self::assertSame(array_filter($expected, static fn (array $range): bool => !$range[2]) === [], $day->closed);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('starts')]
    public function testStarts(string $exception, string $from, string $to, array $expected): void
    {
        $starts = self::exception($exception)->rule->startsBetween(new \DateTimeImmutable($from), new \DateTimeImmutable($to));

        self::assertSame($expected, array_map(static fn (\DateTimeImmutable $start): string => $start->format('Y-m-d'), $starts));
    }

    #[DataProvider('easter')]
    public function testEasterSunday(int $year, string $expected): void
    {
        self::assertSame($expected, EasterDate::sunday($year)->format('Y-m-d'));
    }

    /**
     * @param list<array{string, string, bool}> $ranges
     * @param list<string>                      $expected
     */
    #[DataProvider('validation')]
    public function testValidation(array $ranges, array $expected): void
    {
        self::assertSame($expected, DayValidator::errors(self::day($ranges)));
    }

    /** @return iterable<string, array<mixed>> */
    public static function days(): iterable
    {
        foreach (self::cases()['days'] as $case) {
            yield $case['name'] => [$case['schedules'], $case['exceptions'], $case['date'], $case['expected']];
        }
    }

    /** @return iterable<string, array<mixed>> */
    public static function starts(): iterable
    {
        foreach (self::cases()['starts'] as $case) {
            yield $case['exception'] => [$case['exception'], $case['from'], $case['to'], $case['expected']];
        }
    }

    /** @return iterable<string, array<mixed>> */
    public static function easter(): iterable
    {
        foreach (self::cases()['easter'] as $year => $sunday) {
            yield (string) $year => [(int) $year, $sunday];
        }
    }

    /** @return iterable<string, array<mixed>> */
    public static function validation(): iterable
    {
        foreach (self::cases()['validation'] as $case) {
            yield $case['expected'][0] ?? 'valid' => [$case['ranges'], $case['expected']];
        }
    }

    private static function schedule(string $name): Schedule
    {
        $data = self::cases()['schedules'][$name];

        return new Schedule(new \DateTimeImmutable($data['validFrom']), array_map(self::day(...), $data['weekdays']));
    }

    private static function exception(string $name): ExceptionRule
    {
        $data = self::cases()['exceptions'][$name];
        $rule = new RepeatRule(
            RepeatType::from($data['type']),
            new \DateTimeImmutable($data['start']),
            $data['everyMonths'] ?? null,
            $data['weekOrdinal'] ?? null,
            $data['weekday'] ?? null,
            $data['easterOffset'] ?? null,
        );

        return new ExceptionRule($data['id'], $name, $rule, $data['length'], self::day($data['ranges']));
    }

    /** @param list<array{string, string, bool}> $ranges */
    private static function day(array $ranges): Day
    {
        return new Day(array_map(static fn (array $range): TimeRange => new TimeRange(...$range), $ranges));
    }

    /** @return array<string, mixed> */
    private static function cases(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/cases.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}

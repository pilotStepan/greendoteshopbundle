<?php

namespace Greendot\EshopBundle\Tests\OpeningHours;

use Greendot\EshopBundle\OpeningHours\Day;
use Greendot\EshopBundle\OpeningHours\DayValidator;
use Greendot\EshopBundle\OpeningHours\TimeRange;
use PHPUnit\Framework\TestCase;

class DayValidatorTest extends TestCase
{
    public function testOverlapIsFoundInUnsortedRanges(): void
    {
        $day = new Day([new TimeRange('12:30', '16:00'), new TimeRange('08:00', '13:00')]);

        self::assertSame(['overlap'], DayValidator::errors($day));
    }

    public function testRangeInsideALongerOneOverlapsEvenWithAnotherBetween(): void
    {
        $day = new Day([new TimeRange('08:00', '16:00'), new TimeRange('09:00', '10:00'), new TimeRange('11:00', '12:00')]);

        self::assertSame(['overlap'], DayValidator::errors($day));
    }

    public function testEachErrorIsReportedOnce(): void
    {
        $day = new Day([new TimeRange('x', '10:00'), new TimeRange('11:00', '99:00')]);

        self::assertSame(['invalid_time'], DayValidator::errors($day));
    }

    public function testDayWithoutRangesIsValid(): void
    {
        self::assertSame([], DayValidator::errors(new Day([], 'zavřeno')));
    }
}

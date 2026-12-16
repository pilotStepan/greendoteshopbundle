<?php

namespace Greendot\EshopBundle\OpeningHours;

/**
 * Consecutive days on which one exception applies, for announcing it to visitors.
 */
final readonly class Announcement
{
    public function __construct(
        public int $exceptionId,
        public string $name,
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
        public Day $day,
    ) {}
}

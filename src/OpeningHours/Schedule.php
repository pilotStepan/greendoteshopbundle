<?php

namespace Greendot\EshopBundle\OpeningHours;

/**
 * Usual hours valid from a date until the next schedule starts.
 */
final readonly class Schedule
{
    /** @param array<int, Day> $weekdays 1 (Monday) to 7 (Sunday) */
    public function __construct(
        public \DateTimeImmutable $validFrom,
        public array $weekdays,
        public ?string $note = null,
    ) {}

    public function weekday(int $weekday): Day
    {
        return $this->weekdays[$weekday] ?? new Day();
    }
}

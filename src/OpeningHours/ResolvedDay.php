<?php

namespace Greendot\EshopBundle\OpeningHours;

/**
 * Final hours of one date, after exceptions.
 */
final readonly class ResolvedDay
{
    /** @param list<TimeRange> $ranges */
    public function __construct(
        public \DateTimeImmutable $date,
        public array $ranges,
        public bool $closed,
        public ?string $note,
        public ?int $exceptionId,
    ) {}
}

<?php

namespace Greendot\EshopBundle\OpeningHours;

final readonly class Day
{
    /** @param list<TimeRange> $ranges */
    public function __construct(
        public array $ranges = [],
        public ?string $note = null,
    ) {}

    public function isClosed(): bool
    {
        foreach ($this->ranges as $range) {
            if (!$range->closed) {
                return false;
            }
        }

        return true;
    }
}

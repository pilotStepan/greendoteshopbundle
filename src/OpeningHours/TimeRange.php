<?php

namespace Greendot\EshopBundle\OpeningHours;

final readonly class TimeRange
{
    /**
     * @param string $from HH:MM
     * @param string $to   HH:MM
     */
    public function __construct(
        public string $from,
        public string $to,
        public bool $closed = false,
        public ?string $note = null,
    ) {}
}

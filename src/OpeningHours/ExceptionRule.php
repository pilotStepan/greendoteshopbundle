<?php

namespace Greendot\EshopBundle\OpeningHours;

final readonly class ExceptionRule
{
    public function __construct(
        public int $id,
        public string $name,
        public RepeatRule $rule,
        public int $lengthDays,
        public Day $day,
    ) {}

    public function covers(\DateTimeImmutable $date): bool
    {
        $earliestStart = $date->modify(sprintf('-%d days', max(0, $this->lengthDays - 1)));

        return $this->rule->startsBetween($earliestStart, $date) !== [];
    }
}

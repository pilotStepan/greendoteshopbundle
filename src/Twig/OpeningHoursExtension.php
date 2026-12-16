<?php

namespace Greendot\EshopBundle\Twig;

use Greendot\EshopBundle\Service\OpeningHours\OpeningHoursProvider;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class OpeningHoursExtension extends AbstractExtension
{
    public function __construct(private readonly OpeningHoursProvider $openingHours)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('opening_hours', $this->openingHours->forCategory(...)),
        ];
    }
}

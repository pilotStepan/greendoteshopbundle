<?php

namespace Greendot\EshopBundle\Service\ShortCodes;

use Greendot\EshopBundle\Entity\Project\Category;
use Greendot\EshopBundle\Repository\Project\CategoryRepository;
use Greendot\EshopBundle\Service\OpeningHours\OpeningHoursProvider;
use Twig\Environment;

/**
 * Opening hours of the current category (@@OPENING-HOURS@@) or of another one (@@OPENING-HOURS:45@@).
 */
class OpeningHours extends ShortCodeBase implements ShortCodeInterface
{
    public function __construct(
        private readonly Environment          $twig,
        private readonly OpeningHoursProvider $openingHours,
        private readonly CategoryRepository   $categories,
    ) {}

    function regex(): string
    {
        // leading zeros stay out of the group: json_decode('045') in ShortCodeBase would give null
        return '/@@OPENING-HOURS(?::0*(\d+))?@@/';
    }

    function supportedFields(): array
    {
        return [
            Category::class => ['html'],
        ];
    }

    function replaceableContent(object $object, ?array $data = null): string
    {
        // ShortCodeBase json_decodes the captured id, so it arrives as [45]
        $category = isset($data[0]) ? $this->categories->find((int) $data[0]) : $object;
        if (!$category instanceof Category || ($category !== $object && !$category->getIsActive())) {
            return '';
        }

        $hours = $this->openingHours->forCategory($category);
        if ($hours === null) {
            return '';
        }

        return $this->twig->render('@GreendotEshop/opening_hours/default.html.twig', [
            'category' => $category,
            'hours'    => $hours,
        ]);
    }
}

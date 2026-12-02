<?php

namespace Greendot\EshopBundle\Service\Upload;

use Greendot\EshopBundle\Entity\Project\Category;
use Greendot\EshopBundle\Entity\Project\Event;
use Greendot\EshopBundle\Entity\Project\InformationBlock;
use Greendot\EshopBundle\Entity\Project\Person;
use Greendot\EshopBundle\Entity\Project\Producer;
use Greendot\EshopBundle\Entity\Project\Product;
use Greendot\EshopBundle\Entity\Project\ProductVariant;
use Greendot\EshopBundle\Entity\Project\Upload;
use Greendot\EshopBundle\Entity\Project\UploadGroup;
use Greendot\EshopBundle\Enum\UploadGroupTypeEnum;

/**
 * An owner's upload groups of one type as ordered, named sections (e.g. attachments on a page).
 */
class UploadSections
{
    /**
     * Sections ordered by the owner-join sequence (NULL last, then group id); uploads ordered by sequence
     * (NULL last, then id). Sections without a downloadable upload are left out.
     *
     * @return list<array{group: UploadGroup, name: ?string, uploads: list<Upload>}>
     */
    public function get(object $owner, UploadGroupTypeEnum $type = UploadGroupTypeEnum::ATTACHMENT): array
    {
        $links = [];
        foreach ($this->links($owner) as $link) {
            if ($link->getUploadGroup()?->getType() === $type) {
                $links[] = $link;
            }
        }
        usort($links, static fn (object $a, object $b): int => self::compare(
            $a->getSequence(),
            $b->getSequence(),
        ) ?: self::compare($a->getUploadGroup()->getId(), $b->getUploadGroup()->getId()));

        $thumbnailId = $owner instanceof Category ? $owner->getUpload()?->getId() : null;

        $sections = [];
        foreach ($links as $link) {
            $group = $link->getUploadGroup();
            $uploads = [];
            foreach ($group->getUpload() as $upload) {
                if (!$upload->getPath()) {
                    continue;
                }
                if ($thumbnailId !== null && $upload->getId() === $thumbnailId) {
                    continue;
                }
                $uploads[] = $upload;
            }
            if ($uploads === []) {
                continue;
            }
            usort($uploads, static fn (Upload $a, Upload $b): int => self::compare(
                $a->getSequence(),
                $b->getSequence(),
            ) ?: self::compare($a->getId(), $b->getId()));

            $sections[] = ['group' => $group, 'name' => $group->getName(), 'uploads' => $uploads];
        }

        return $sections;
    }

    /**
     * @return iterable<object> join rows
     */
    private function links(object $owner): iterable
    {
        return match (true) {
            $owner instanceof Category => $owner->getCategoryUploadGroups(),
            $owner instanceof Product => $owner->getProductUploadGroups(),
            $owner instanceof ProductVariant => $owner->getProductVariantUploadGroups(),
            $owner instanceof Event => $owner->getEventUploadGroups(),
            $owner instanceof Person => $owner->getPersonUploadGroups(),
            $owner instanceof Producer => $owner->getProducerUploadGroups(),
            $owner instanceof InformationBlock => $owner->getInformationBlockUploadGroups(),
            default => throw new \InvalidArgumentException(sprintf('Unsupported owner class: "%s"', $owner::class)),
        };
    }

    /** Ascending, null last. */
    private static function compare(?int $a, ?int $b): int
    {
        if ($a === $b) {
            return 0;
        }
        if ($a === null) {
            return 1;
        }
        if ($b === null) {
            return -1;
        }

        return $a <=> $b;
    }
}

<?php

namespace Greendot\EshopBundle\Twig;

use Greendot\EshopBundle\Entity\Project\Upload;
use Greendot\EshopBundle\Entity\Project\UploadGroup;
use Greendot\EshopBundle\Enum\UploadGroupTypeEnum;
use Greendot\EshopBundle\Service\Upload\UploadSections;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class UploadSectionsExtension extends AbstractExtension
{
    public function __construct(private readonly UploadSections $uploadSections)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('attachment_sections', [$this, 'attachmentSections']),
        ];
    }

    /**
     * @return list<array{group: UploadGroup, name: ?string, uploads: list<Upload>}>
     */
    public function attachmentSections(object $owner, string $type = 'attachment'): array
    {
        $enum = match ($type) {
            'attachment' => UploadGroupTypeEnum::ATTACHMENT,
            'video' => UploadGroupTypeEnum::VIDEO,
            'audio' => UploadGroupTypeEnum::AUDIO,
            default => throw new \InvalidArgumentException(sprintf('Unsupported upload section type: "%s"', $type)),
        };

        return $this->uploadSections->get($owner, $enum);
    }
}

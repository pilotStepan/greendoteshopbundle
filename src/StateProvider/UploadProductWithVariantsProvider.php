<?php

namespace Greendot\EshopBundle\StateProvider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Greendot\EshopBundle\Entity\Project\Transportation;
use Greendot\EshopBundle\Repository\Project\TransportationRepository;
use Greendot\EshopBundle\Repository\Project\UploadRepository;
use Symfony\Component\HttpFoundation\RequestStack;

use function PHPUnit\Framework\throwException;

readonly class UploadProductWithVariantsProvider implements ProviderInterface
{
    public function __construct(
        private UploadRepository            $uploadRepository,
        private RequestStack                $requestStack,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array|null|object
    {
        // The operation is stateless, so the Gedmo listener keeps the default locale: translate in the query.
        $locale = $this->requestStack->getCurrentRequest()?->getLocale();

        return $this->uploadRepository->getProductWithVariantsUploads((int) $uriVariables['id'], $locale);
    }
}
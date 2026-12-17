<?php

namespace Greendot\EshopBundle\StateProvider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Symfony\Component\HttpFoundation\Response;
use Greendot\EshopBundle\Service\ManagePurchase;
use Greendot\EshopBundle\Entity\Project\Purchase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Greendot\EshopBundle\Repository\Project\PurchaseRepository;
use Greendot\EshopBundle\Service\Price\CalculatedPricesService;
use Greendot\EshopBundle\Service\PurchaseLinesLoader;

readonly class PurchaseStateProvider implements ProviderInterface
{
    public function __construct(
        private PurchaseRepository      $purchaseRepository,
        private ManagePurchase          $managePurchase,
        private CalculatedPricesService $calculatedPricesService,
        private PurchaseLinesLoader     $purchaseLinesLoader,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): Purchase
    {
        $purchase = $this->purchaseRepository->findOneBySession();
        if (!$purchase) {
            throw new HttpException(Response::HTTP_NO_CONTENT, 'No purchase in session');
        }

        $this->purchaseLinesLoader->load($purchase);
        $this->managePurchase->preparePrices($purchase);
        $this->calculatedPricesService->makeCalculatedPricesForPurchaseWithVariants($purchase);
        return $purchase;
    }
}
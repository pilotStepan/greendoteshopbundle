<?php

namespace Greendot\EshopBundle\StateProcessor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Greendot\EshopBundle\AdClick\AdClickTracker;
use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\Service\ManagePurchase;
use Greendot\EshopBundle\Service\Price\CalculatedPricesService;
use Greendot\EshopBundle\Service\PurchaseLinesLoader;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * CartStateProcessor is responsible for processing the cart state on patch operation.
 * specifically, setting the branch if exactly one branch is associated with the transportation,
 * and refreshing the cart's ad clicks.
 */
class CartStateProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface      $inner,
        private ManagePurchase          $managePurchase,
        private CalculatedPricesService $calculatedPricesService,
        private AdClickTracker          $adClickTracker,
        private PurchaseLinesLoader     $purchaseLinesLoader,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Purchase
    {
        assert($data instanceof Purchase);

        $transportation = $data->getTransportation();

        // If the transportation is set and has exactly one branch, set that branch on the purchase.
        if ($transportation && $transportation->getBranches()->count() === 1) {
            $branch = $transportation->getBranches()->first();
            $data->setBranch($branch);
        }

        // If the transportation is unset, clear the branch on the purchase.
        if (!$transportation && $data->getBranch()) {
            $data->setBranch(null);
        }

        $branch = $data->getBranch();
        if ($transportation && $branch && !$transportation->getBranches()->contains($branch)) {
            $data->setBranch(null);
        }

        // Every cart change refreshes the clicks, like an add-to-cart.
        $this->adClickTracker->assignToPurchase($data);

        $persisted = $this->inner->process($data, $operation, $uriVariables, $context);
        assert($persisted instanceof Purchase);

        $persisted->setCalculatedPrices([]);
        $persisted->setCalculatedMoney([]);
        foreach ($persisted->getProductVariants() as $purchaseProductVariant) {
            $purchaseProductVariant->setCalculatedPrices([]);
            $purchaseProductVariant->setCalculatedMoney([]);
        }

        // Recalculate prices after persisting so the response reflects the updated Transportation/PaymentType.
        $this->purchaseLinesLoader->load($persisted);
        $this->managePurchase->preparePrices($persisted);
        $this->calculatedPricesService->makeCalculatedPricesForPurchaseWithVariants($persisted);

        return $persisted;
    }
}
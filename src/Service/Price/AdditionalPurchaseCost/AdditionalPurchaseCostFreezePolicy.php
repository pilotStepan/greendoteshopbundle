<?php

namespace Greendot\EshopBundle\Service\Price\AdditionalPurchaseCost;

use Greendot\EshopBundle\Entity\Project\Purchase;

/**
 * The checkout transition links the costs that applied (PurchaseStateSubscriber) and issues the purchase, which then
 * keeps them, as it keeps its prices.
 */
class AdditionalPurchaseCostFreezePolicy implements AdditionalPurchaseCostFreezePolicyInterface
{
    public function isFrozen(Purchase $purchase): bool
    {
        return $purchase->isIssued();
    }
}

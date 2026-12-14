<?php

namespace Greendot\EshopBundle\Service\Price\AdditionalPurchaseCost;

use Greendot\EshopBundle\Entity\Project\Purchase;

/**
 * Decides whether a purchase keeps the additional costs linked to it (Purchase::getAdditionalPurchaseCosts())
 * or still takes the ones that currently apply (AdditionalPurchaseCostProvider).
 *
 * The default freezes them once the purchase is issued. A tenant that issues earlier than it links the costs
 * aliases this interface to its own implementation in config/services.yaml.
 */
interface AdditionalPurchaseCostFreezePolicyInterface
{
    public function isFrozen(Purchase $purchase): bool;
}

<?php

namespace Greendot\EshopBundle\Service\Price;

use Greendot\EshopBundle\Entity\Project\AdditionalPurchaseCost;

class AdditionalPurchaseCostCalculatedPrice
{
    public int $id;

    public function __construct(
        public AdditionalPurchaseCost $additionalPurchaseCost,
        public ?float $price = null
    )
    {
        $this->id = $additionalPurchaseCost->getId();
    }
}

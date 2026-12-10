<?php

namespace Greendot\EshopBundle\Tests\Entity;

use Greendot\EshopBundle\Entity\Project\AdditionalPurchaseCost;
use Greendot\EshopBundle\Entity\Project\Purchase;
use PHPUnit\Framework\TestCase;

class AdditionalPurchaseCostTest extends TestCase
{
    public function testNewCostHasNoPurchases(): void
    {
        self::assertCount(0, (new AdditionalPurchaseCost())->getPurchases());
    }

    public function testAddingAPurchaseLinksBothSides(): void
    {
        $cost = new AdditionalPurchaseCost();
        $purchase = new Purchase();

        $cost->addPurchase($purchase);

        self::assertTrue($cost->getPurchases()->contains($purchase));
        self::assertTrue($purchase->getAdditionalPurchaseCosts()->contains($cost));

        $cost->removePurchases($purchase);

        self::assertCount(0, $cost->getPurchases());
        self::assertCount(0, $purchase->getAdditionalPurchaseCosts());
    }
}

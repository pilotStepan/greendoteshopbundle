<?php

namespace Greendot\EshopBundle\Tests\Service\Price;

use Doctrine\Common\Collections\ArrayCollection;
use Greendot\EshopBundle\Entity\Project\AdditionalPurchaseCost;
use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\Enum\DiscountCalculationType as DiscCalc;
use Greendot\EshopBundle\Enum\VatCalculationType as VatCalc;
use Greendot\EshopBundle\Service\Price\AdditionalPurchaseCost\AdditionalPurchaseCostFreezePolicy;
use Greendot\EshopBundle\Service\Price\AdditionalPurchaseCost\AdditionalPurchaseCostFreezePolicyInterface;
use Greendot\EshopBundle\Service\Price\AdditionalPurchaseCost\AdditionalPurchaseCostInterface;
use Greendot\EshopBundle\Service\Price\AdditionalPurchaseCost\AdditionalPurchaseCostProvider;
use Greendot\EshopBundle\Service\Price\PurchasePrice;
use Greendot\EshopBundle\Tests\Service\Price\PriceCalculationFactoryUtil as FactoryUtil;
use PHPUnit\Framework\MockObject\MockObject;

class AdditionalPurchaseCostPriceTest extends PriceCalculationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->handlingPriceRepository->method('GetByDate')
            ->willReturnCallback(fn($entity) => $entity->getHandlingPrices()->first() ?: null);
    }

    public function testPurchaseNotYetIssuedTakesCurrentlyApplicableCostsWhateverItsPlace(): void
    {
        // a tenant place outside draft/wishlist/cart
        $purchase = $this->purchaseWithTwoVatRates(inEditablePlace: false);

        $pp = $this->price($purchase, FactoryUtil::makeAdditionalPurchaseCost(1, 50, 21));

        $this->assertEqualsWithDelta(250.0, $pp->getPrice(true), 0.001);
    }

    public function testIssuedPurchaseKeepsCostsLinkedWhenItWasIssuedWhateverItsPlace(): void
    {
        // a tenant may move an issued purchase back to an editable-looking place
        $purchase = $this->purchaseWithTwoVatRates(
            issuedWithCosts: [FactoryUtil::makeAdditionalPurchaseCost(2, 30, 21)],
        );

        $pp = $this->price($purchase, FactoryUtil::makeAdditionalPurchaseCost(1, 50, 21));

        $this->assertEqualsWithDelta(230.0, $pp->getPrice(true), 0.001);
    }

    /** A tenant that issues early (BDL inquiries) keeps the costs open until its own step links them. */
    public function testIssuedPurchaseTakesCurrentlyApplicableCostsWhileThePolicySaysTheyAreNotFrozen(): void
    {
        $purchase = $this->purchaseWithTwoVatRates(issuedWithCosts: []);
        $notFrozen = new class implements AdditionalPurchaseCostFreezePolicyInterface {
            public function isFrozen(Purchase $purchase): bool
            {
                return false;
            }
        };

        $pp = $this->price($purchase, FactoryUtil::makeAdditionalPurchaseCost(1, 50, 21), freezePolicy: $notFrozen);

        $this->assertEqualsWithDelta(250.0, $pp->getPrice(true), 0.001);
    }

    public function testDefaultPolicyFreezesCostsOfIssuedPurchases(): void
    {
        $policy = new AdditionalPurchaseCostFreezePolicy();

        $this->assertFalse($policy->isFrozen(new Purchase()));
        $this->assertTrue($policy->isFrozen((new Purchase())->issue()));
    }

    public function testPriceByVatAddsCostOnlyToItsOwnVatRate(): void
    {
        $pp = $this->price($this->purchaseWithTwoVatRates(), FactoryUtil::makeAdditionalPurchaseCost(1, 50, 21));

        $this->assertEqualsWithDelta(150.0, $pp->getPrice(true, 21.0), 0.001);
        $this->assertEqualsWithDelta(100.0, $pp->getPrice(true, 12.0), 0.001);
    }

    public function testPriceWithoutServicesLeavesOutAdditionalCosts(): void
    {
        $pp = $this->price($this->purchaseWithTwoVatRates(), FactoryUtil::makeAdditionalPurchaseCost(1, 50, 21));

        $this->assertEqualsWithDelta(200.0, $pp->getPrice(false), 0.001);
        $this->assertEqualsWithDelta(250.0, $pp->getPrice(true), 0.001);
        $this->assertEqualsWithDelta(200.0, $pp->getPrice(true, null, includeAdditionalPurchaseCosts: false), 0.001);
    }

    public function testExposesVatRatesOfAppliedCosts(): void
    {
        $pp = $this->price(
            $this->purchaseWithTwoVatRates(),
            FactoryUtil::makeAdditionalPurchaseCost(1, 50, 10),
            FactoryUtil::makeAdditionalPurchaseCost(2, 20, 10),
        );

        $this->assertSame([10.0], $pp->getAdditionalCostVatPercentages());
    }

    /**
     * 100 without VAT at 21 % and 100 without VAT at 12 %.
     *
     * @param AdditionalPurchaseCost[]|null $issuedWithCosts null: not issued yet
     */
    private function purchaseWithTwoVatRates(bool $inEditablePlace = true, ?array $issuedWithCosts = null): Purchase&MockObject
    {
        $purchase = $this->createPurchase([
            ['amount' => 1, 'prices' => [['price' => FactoryUtil::makePrice(100, 21), 'discounted' => null]]],
            ['amount' => 1, 'prices' => [['price' => FactoryUtil::makePrice(100, 12), 'discounted' => null]]],
        ], clientDiscount: null, vouchers: null);
        $purchase->method('hasAnyPlace')->willReturn($inEditablePlace);
        $purchase->method('isIssued')->willReturn($issuedWithCosts !== null);
        $purchase->method('getAdditionalPurchaseCosts')->willReturn(new ArrayCollection($issuedWithCosts ?? []));

        return $purchase;
    }

    private function price(
        Purchase $purchase,
        AdditionalPurchaseCost $cost,
        ?AdditionalPurchaseCost $otherCost = null,
        ?AdditionalPurchaseCostFreezePolicyInterface $freezePolicy = null,
    ): PurchasePrice
    {
        $applicable = array_filter([$cost, $otherCost]);
        $costs = array_map(static fn(AdditionalPurchaseCost $cost) => new class($cost) implements AdditionalPurchaseCostInterface {
            public function __construct(private readonly AdditionalPurchaseCost $cost) {}

            public function getAdditionalPurchaseCost(): AdditionalPurchaseCost
            {
                return $this->cost;
            }

            public function isApplicable(Purchase $purchase): bool
            {
                return true;
            }

            public function includeFree(): bool
            {
                return true;
            }
        }, $applicable);

        return $this->createPurchasePrice(
            $purchase,
            VatCalc::WithoutVAT,
            DiscCalc::WithDiscount,
            FactoryUtil::czk(),
            new AdditionalPurchaseCostProvider($costs),
            $freezePolicy,
        );
    }
}

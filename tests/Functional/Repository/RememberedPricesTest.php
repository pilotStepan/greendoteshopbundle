<?php

namespace Greendot\EshopBundle\Tests\Functional\Repository;

use Greendot\EshopBundle\Entity\Project\HandlingPrice;
use Greendot\EshopBundle\Entity\Project\Price;
use Greendot\EshopBundle\Entity\Project\ProductProduct;
use Greendot\EshopBundle\Entity\Project\ProductVariant;
use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\Entity\Project\PurchaseProductVariant;
use Greendot\EshopBundle\Entity\Project\Transportation;
use Greendot\EshopBundle\Repository\Project\HandlingPriceRepository;
use Greendot\EshopBundle\Repository\Project\PriceRepository;
use Greendot\EshopBundle\Repository\Project\ProductProductRepository;
use Greendot\EshopBundle\Tests\App\ApiTestCase;
use Greendot\EshopBundle\Tests\App\Factory\ProductVariantFactory;
use Greendot\EshopBundle\Tests\App\Factory\TransportationFactory;

/**
 * The rows that pricing a purchase reads again and again. Some tests change the tables behind Doctrine's back:
 * the old value coming back means the answer was remembered, the new one means the database was asked.
 */
class RememberedPricesTest extends ApiTestCase
{
    private const NOW = '2026-01-01 12:00:00';

    private PriceRepository $prices;
    private ProductProductRepository $links;
    private HandlingPriceRepository $handlingPrices;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prices = $this->getEntityManager()->getRepository(Price::class);
        $this->links = $this->getEntityManager()->getRepository(ProductProduct::class);
        $this->handlingPrices = $this->getEntityManager()->getRepository(HandlingPrice::class);
    }

    public function testRememberedPricesAreTheOnesTheDatabaseFinds(): void
    {
        $variant = $this->variant();
        $this->addPrice($variant, 100);
        $this->addPrice($variant, 90, ['discount' => 10]);
        $this->addPrice($variant, 95, ['discount' => 20]);
        $this->addPrice($variant, 80, ['minimal_amount' => 5]);
        $this->addPrice($variant, 70, ['minimal_amount' => 10, 'vat' => 12]);
        $this->addPrice($variant, 1, ['valid_from' => '2026-01-01 12:00:01']);
        $this->addPrice($variant, 2, ['valid_until' => '2026-01-01 11:59:59']);
        $this->addPrice($variant, 85, ['minimal_amount' => 4, 'valid_from' => self::NOW, 'valid_until' => self::NOW]);
        $without = $this->variant();

        $arguments = [[$variant, 1], [$variant, 4], [$variant, 10], [$variant, null], [$variant, 0], [$variant, 10, 12], [$without, 1]];
        $find = fn (array $a) => $this->prices->findPricesByDateAndProductVariantNew($a[0], $this->now(), ...array_slice($a, 1));
        $queried = array_map($find, $arguments);
        $queriedAmounts = [$this->prices->getMinimalAmount($variant, $this->now()), $this->prices->getMinimalAmount($without, $this->now())];

        $this->prices->rememberPrices([$variant->getId(), $without->getId()], $this->now());
        $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM price');

        self::assertSame($queried, array_map($find, $arguments));
        self::assertSame([1, 0], $queriedAmounts);
        self::assertSame($queriedAmounts, [$this->prices->getMinimalAmount($variant, $this->now()), $this->prices->getMinimalAmount($without, $this->now())]);
    }

    public function testOtherVariantsAndSecondsAreStillQueried(): void
    {
        [$remembered, $other] = [$this->variant(), $this->variant()];
        $this->addPrice($remembered, 100);
        $this->addPrice($other, 200);
        $this->addPrice($remembered, 50, ['minimal_amount' => 2, 'valid_from' => '2026-01-01 12:00:01']);
        $this->prices->rememberPrices([$remembered->getId()], $this->now());

        self::assertSame([200.0], $this->regularPrices($other, self::NOW));
        self::assertSame([100.0], $this->regularPrices($remembered, self::NOW));
        self::assertSame([50.0, 100.0], $this->regularPrices($remembered, '2026-01-01 12:00:01'));
    }

    /** @dataProvider waysToForget */
    public function testEverythingIsQueriedAgainAfter(callable $forget): void
    {
        [$parent, $child] = [$this->variant(), $this->variant()];
        $this->addPrice($child, 100);
        $transportation = TransportationFactory::createOne()->object();
        $this->addHandlingPrice($transportation, 50);
        $this->addLink($parent, $child, 10);
        $line = $this->purchase($parent, $child)->getProductVariants()->last();

        $this->prices->rememberPrices([$child->getId()], $this->now());
        $this->handlingPrices->GetByDate($transportation, $this->now());
        $this->links->getForPurchaseProductVariant($line);
        foreach (['price', 'handling_price', 'product_product'] as $table) {
            $this->getEntityManager()->getConnection()->executeStatement("DELETE FROM $table");
        }
        self::assertSame([100.0], $this->regularPrices($child, self::NOW));
        self::assertNotNull($this->handlingPrices->GetByDate($transportation, $this->now()));
        self::assertNotNull($this->links->getForPurchaseProductVariant($line));

        $forget($this);

        self::assertSame([], $this->regularPrices($child, self::NOW));
        self::assertNull($this->handlingPrices->GetByDate($transportation, $this->now()));
        self::assertNull($this->links->getForPurchaseProductVariant($line));
    }

    public static function waysToForget(): iterable
    {
        yield 'a flush' => [static fn (self $test) => $test->getEntityManager()->flush()];
        yield 'a clear' => [static fn (self $test) => $test->getEntityManager()->clear()];
        yield 'the next message in a worker' => [static fn () => self::getContainer()->get('services_resetter')->reset()];
    }

    public function testHandlingPriceIsKeptApartByServiceAndDate(): void
    {
        [$one, $two] = [TransportationFactory::createOne()->object(), TransportationFactory::createOne()->object()];
        $this->addHandlingPrice($one, 50);
        $this->addHandlingPrice($two, 70);
        $this->addHandlingPrice($two, 80, '2026-02-01 00:00:00');
        $this->getEntityManager()->getConnection()->executeStatement(
            "UPDATE handling_price SET valid_until = '2026-01-31 23:59:59' WHERE price = 70",
        );

        self::assertEquals(50, $this->handlingPrices->GetByDate($one, $this->now())?->getPrice());
        self::assertEquals(70, $this->handlingPrices->GetByDate($two, $this->now())?->getPrice());
        self::assertEquals(80, $this->handlingPrices->GetByDate($two, new \DateTime('2026-02-01'))?->getPrice());
    }

    public function testLineGetsItsBestLinkFromTheSamePurchase(): void
    {
        [$parent, $betterParent, $child, $outside] = [$this->variant(), $this->variant(), $this->variant(), $this->variant()];
        $this->addLink($parent, $child, 10);
        $this->addLink($betterParent, $child, 20);
        $this->addLink($outside, $child, 90);
        $this->addLink($child, $child, 80);
        $this->addLink($child, $outside, 70);

        $purchase = $this->purchase($parent, $betterParent, $child);

        self::assertSame([null, null, 20], $this->linkDiscounts($purchase));
    }

    public function testLinksFollowTheCartWhenItChanges(): void
    {
        [$parent, $child, $betterParent] = [$this->variant(), $this->variant(), $this->variant()];
        $this->addLink($parent, $child, 10);
        $this->addLink($betterParent, $child, 20);
        $purchase = $this->purchase($parent, $child);
        self::assertSame([null, 10], $this->linkDiscounts($purchase));

        $purchase->addProductVariant((new PurchaseProductVariant())->setProductVariant($betterParent)->setAmount(1));

        self::assertSame([null, 20, null], $this->linkDiscounts($purchase));
        self::assertSame([null, 10], $this->linkDiscounts($this->purchase($parent, $child)));
    }

    /** @return list<?int> */
    private function linkDiscounts(Purchase $purchase): array
    {
        return array_values($purchase->getProductVariants()->map(
            fn (PurchaseProductVariant $line) => $this->links->getForPurchaseProductVariant($line)?->getDiscount(),
        )->toArray());
    }

    /** @return list<float> */
    private function regularPrices(ProductVariant $variant, string $date): array
    {
        return array_map(
            static fn (array $prices) => (float) $prices['price']->getPrice(),
            array_values($this->prices->findPricesByDateAndProductVariantNew($variant, new \DateTime($date), 100)),
        );
    }

    private function now(): \DateTime
    {
        return new \DateTime(self::NOW);
    }

    private function variant(): ProductVariant
    {
        return ProductVariantFactory::createOne(['isActive' => true])->object();
    }

    private function purchase(ProductVariant ...$variants): Purchase
    {
        $purchase = new Purchase();
        foreach ($variants as $variant) {
            $purchase->addProductVariant((new PurchaseProductVariant())->setProductVariant($variant)->setAmount(1));
        }

        return $purchase;
    }

    private function addPrice(ProductVariant $variant, float $price, array $values = []): void
    {
        $this->insert('price', $values + [
            'product_variant_id' => $variant->getId(),
            'price' => $price,
            'vat' => 21,
            'minimal_amount' => 1,
            'is_package' => 0,
            'valid_from' => '2020-01-01 00:00:00',
            'created' => '2020-01-01 00:00:00',
        ]);
    }

    private function addHandlingPrice(Transportation $transportation, float $price, string $validFrom = '2020-01-01 00:00:00'): void
    {
        $this->insert('handling_price', [
            'transportation_id' => $transportation->getId(),
            'price' => $price,
            'vat' => 21,
            'discount' => 0,
            'valid_from' => $validFrom,
        ]);
    }

    private function addLink(ProductVariant $parent, ProductVariant $child, int $discount): void
    {
        $this->insert('product_product', [
            'parent_product_id' => $parent->getProduct()->getId(),
            'children_product_id' => $child->getProduct()->getId(),
            'discount' => $discount,
            'sequence' => 1,
        ]);
    }

    private function insert(string $table, array $values): void
    {
        $this->getEntityManager()->getConnection()->insert($table, $values);
    }
}

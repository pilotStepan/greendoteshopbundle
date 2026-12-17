<?php

namespace Greendot\EshopBundle\Tests\Functional\Repository;

use Greendot\EshopBundle\Entity\Project\Price;
use Greendot\EshopBundle\Entity\Project\Product;
use Greendot\EshopBundle\Repository\Project\PriceRepository;
use Greendot\EshopBundle\Tests\App\ApiTestCase;
use Greendot\EshopBundle\Tests\App\Factory\ProductFactory;
use Greendot\EshopBundle\Tests\App\Factory\ProductVariantFactory;

class CheapestPricesTest extends ApiTestCase
{
    public function testFindsTheSamePriceAsForASingleProduct(): void
    {
        $ids = $this->addProducts(3);
        $withoutPrice = ProductFactory::createOne()->getId();

        $prices = $this->find([...$ids, $withoutPrice]);

        self::assertEqualsCanonicalizing($ids, array_keys($prices));
        foreach ($ids as $i => $id) {
            self::assertEquals(100 + $i, $prices[$id]->getPrice());
            $product = $this->getEntityManager()->find(Product::class, $id);
            self::assertSame($this->repository()->findCheapestPriceForProduct($product), $prices[$id]);
        }
        self::assertSame([], $this->find([]));
        self::assertSame([], $this->find([$withoutPrice]));
    }

    public function testMoreProductsCostNoMoreQueries(): void
    {
        $few = $this->addProducts(2);
        $many = $this->addProducts(10);
        $this->find($few); // warms caches up

        self::assertSame($this->queriesFor($few), $this->queriesFor($many));
    }

    /** @return array<int, Price> */
    private function find(array $ids): array
    {
        $this->getEntityManager()->clear();

        return $this->repository()->findCheapestPricesForProducts($ids);
    }

    private function queriesFor(array $ids): int
    {
        $count = fn () => (int) $this->getEntityManager()->getConnection()
            ->executeQuery("SHOW SESSION STATUS LIKE 'Questions'")->fetchAssociative()['Value'];

        $before = $count();
        $this->find($ids);

        return $count() - $before;
    }

    private function repository(): PriceRepository
    {
        return $this->getEntityManager()->getRepository(Price::class);
    }

    /** @return list<int> */
    private function addProducts(int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $product = ProductFactory::createOne();
            $ids[] = $product->getId();
            $variant = ProductVariantFactory::createOne(['product' => $product, 'isActive' => true])->getId();
            $dearer = ProductVariantFactory::createOne(['product' => $product, 'isActive' => true])->getId();
            $inactive = ProductVariantFactory::createOne(['product' => $product, 'isActive' => false])->getId();
            $this->addPrice($variant, 100 + $i);
            $this->addPrice($variant, 50, ['minimal_amount' => 10]);
            $this->addPrice($variant, 1, ['valid_until' => '2020-02-01 00:00:00']);
            $this->addPrice($variant, 2, ['valid_from' => '2999-01-01 00:00:00']);
            $this->addPrice($dearer, 200);
            $this->addPrice($inactive, 3);
        }

        return $ids;
    }

    private function addPrice(int $variant, int $price, array $values = []): void
    {
        $this->getEntityManager()->getConnection()->insert('price', $values + [
            'product_variant_id' => $variant, 'price' => $price, 'vat' => 21, 'minimal_amount' => 1, 'is_package' => 0,
            'valid_from' => '2020-01-01 00:00:00', 'created' => '2020-01-01 00:00:00',
        ]);
    }
}

<?php

namespace Greendot\EshopBundle\Tests\Functional\Api;

use Greendot\EshopBundle\Tests\App\ApiTestCase;
use Greendot\EshopBundle\Tests\App\Factory\CurrencyFactory;
use Greendot\EshopBundle\Tests\App\Factory\ProductFactory;
use Greendot\EshopBundle\Tests\App\Factory\ProductVariantFactory;
use Symfony\Component\BrowserKit\Cookie;

/**
 * GET /productProducts/byParent/{id} lists up to 15 related products with all their variants, so it must not query per
 * variant, and only once per product.
 */
class RelatedProductsTest extends ApiTestCase
{
    private int $parentId;
    private int $complementTypeId;
    private int $relatedTypeId;
    private int $sizeGroupId;
    private int $availabilityId;
    private int $labelId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client->disableReboot(); // a reboot between requests would lose the test's transaction

        // As on a page, where the session says which currency to use; otherwise the default one is queried every time
        $session = self::getContainer()->get('session.factory')->createSession();
        $session->set('selectedCurrencyId', CurrencyFactory::createOne()->getId());
        $session->save();
        $this->client->getCookieJar()->set(new Cookie($session->getName(), $session->getId()));

        $this->complementTypeId = $this->insert('product_product_type', ['name' => 'COMPLEMENT', 'description' => '']);
        $this->relatedTypeId = $this->insert('product_product_type', ['name' => 'RELATED', 'description' => '']);
        $this->sizeGroupId = $this->insert('parameter_group', ['name' => 'Velikost']);
        $this->labelId = $this->insert('p_label', ['name' => 'New']);
        $this->availabilityId = $this->insert('availability', [
            'name' => 'In stock', 'description' => '', 'class' => '', 'is_purchasable' => 1, 'sequence' => 1,
        ]);
        $this->parentId = $this->addProduct('parent');
    }

    public function testMoreProductsCostOneQueryEach(): void
    {
        $this->addRelated(2);
        $this->related(); // also warms caches up
        $short = $this->queriesOfRelated();
        $this->addRelated(10);

        // One per product for its cheapest price, and a few when the clock moves to the next second
        self::assertLessThan($short + 10 + 10, $this->queriesOfRelated());
    }

    public function testProductsHaveTheirVariantsAndPrices(): void
    {
        $this->addRelated(2);

        [, $link] = $this->related();

        self::assertSame('RELATED', $link['productProductType']['name']);
        $product = $link['childrenProduct'];
        self::assertSame('product-1', $product['name']);
        self::assertTrue($product['availability']['isPurchasable']);
        self::assertCount(1, $product['labels']);
        self::assertTrue($product['productParameterGroups'][0]['isVariant']);
        self::assertEquals(100, $product['calculatedPrices']['priceNoVat'], 'from the cheapest variant');
        self::assertCount(2, $product['productVariants']);
        [$cheaper, $dearer] = $product['productVariants'];
        self::assertSame('size-0', $cheaper['parameters'][0]['data']);
        self::assertSame('Velikost', $cheaper['parameters'][0]['parameterGroup']['name']);
        self::assertTrue($cheaper['availability']['isPurchasable']);
        self::assertCount(3, $cheaper['price'], 'expired prices too');
        self::assertEquals([1 => 100, 10 => 90], array_map(static fn (array $price) => $price['priceNoVat'], $cheaper['calculatedPrices']));
        self::assertEquals([1 => 110, 10 => 100], array_map(static fn (array $price) => $price['priceNoVat'], $dearer['calculatedPrices']));
    }

    public function testDiscountForBuyingTogetherComesFromTheFirstLink(): void
    {
        $child = $this->addProduct('child');
        $this->link($child, $this->complementTypeId, 20);
        $this->link($child, $this->relatedTypeId, 50);
        $this->link($this->addProduct('other'), $this->relatedTypeId, 0);

        [$complement, $related, $other] = $this->related();

        self::assertEquals(80, $complement['childrenProduct']['calculatedPrices']['priceNoVat']);
        self::assertEquals(80, $complement['childrenProduct']['productVariants'][0]['calculatedPrices'][1]['priceNoVat']);
        self::assertEquals(72, $complement['childrenProduct']['productVariants'][0]['calculatedPrices'][10]['priceNoVat']);
        self::assertEquals(80, $related['childrenProduct']['calculatedPrices']['priceNoVat']);
        self::assertEquals(100, $other['childrenProduct']['calculatedPrices']['priceNoVat']);
    }

    public function testNoRelatedProducts(): void
    {
        self::assertSame([], $this->related());
    }

    private function related(): array
    {
        $this->getEntityManager()->clear();
        $this->client->request('GET', "/productProducts/byParent/$this->parentId", server: ['HTTP_ACCEPT' => 'application/ld+json']);
        self::assertResponseIsSuccessful();
        $response = json_decode($this->client->getResponse()->getContent(), true);

        return $response['member'] ?? $response['hydra:member'];
    }

    private function queriesOfRelated(): int
    {
        $count = fn () => (int) $this->getEntityManager()->getConnection()
            ->executeQuery("SHOW SESSION STATUS LIKE 'Questions'")->fetchAssociative()['Value'];

        $before = $count();
        $this->related();

        return $count() - $before;
    }

    private function addRelated(int $count): void
    {
        $first = (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM product_product');
        for ($i = $first; $i < $first + $count; ++$i) {
            $this->link($this->addProduct("product-$i"), $i % 2 ? $this->relatedTypeId : $this->complementTypeId, 0);
        }
    }

    private function link(int $child, int $type, int $discount): void
    {
        $this->insert('product_product', [
            'parent_product_id' => $this->parentId, 'children_product_id' => $child, 'product_product_type_id' => $type,
            'sequence' => 1, 'discount' => $discount,
        ]);
    }

    private function addProduct(string $name): int
    {
        $product = ProductFactory::createOne(['name' => $name])->getId();
        $this->insert('product_parameter_group', ['product_id' => $product, 'parameter_group_id' => $this->sizeGroupId, 'is_variant' => 1]);
        $this->getEntityManager()->getConnection()->insert('product_label', ['product_id' => $product, 'label_id' => $this->labelId]);
        for ($i = 0; $i < 2; ++$i) {
            $variant = ProductVariantFactory::createOne(['name' => "$name-$i", 'isActive' => true, 'product' => ProductFactory::find($product)])->getId();
            $this->getEntityManager()->getConnection()->update('product_variant', ['availability_id' => $this->availabilityId], ['id' => $variant]);
            $this->insert('parameter', ['data' => "size-$i", 'parameter_group_id' => $this->sizeGroupId, 'product_variant_id' => $variant]);
            $this->addPrice($variant, 100 + 10 * $i, 1);
            $this->addPrice($variant, 90 + 10 * $i, 10);
            $this->addPrice($variant, 1, 5, '2020-02-01 00:00:00');
        }

        return $product;
    }

    private function addPrice(int $variant, int $price, int $minimalAmount, ?string $validUntil = null): void
    {
        $this->insert('price', [
            'product_variant_id' => $variant, 'price' => $price, 'vat' => 21, 'minimal_amount' => $minimalAmount, 'is_package' => 0,
            'valid_from' => '2020-01-01 00:00:00', 'valid_until' => $validUntil, 'created' => '2020-01-01 00:00:00',
        ]);
    }

    private function insert(string $table, array $row): int
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->insert($table, $row);

        return (int) $connection->lastInsertId();
    }
}

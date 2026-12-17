<?php

namespace Greendot\EshopBundle\Tests\Functional\Api;

use Greendot\EshopBundle\Entity\Project\Product;
use Greendot\EshopBundle\Entity\Project\ProductVariant;
use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\Entity\Project\PurchaseProductVariant;
use Greendot\EshopBundle\Service\ManagePurchase;
use Greendot\EshopBundle\Tests\App\ApiTestCase;
use Greendot\EshopBundle\Tests\App\Factory\ClientFactory;
use Greendot\EshopBundle\Tests\App\Factory\PaymentTypeFactory;
use Greendot\EshopBundle\Tests\App\Factory\ProductFactory;
use Greendot\EshopBundle\Tests\App\Factory\ProductVariantFactory;
use Greendot\EshopBundle\Tests\App\Factory\PurchaseFactory;
use Greendot\EshopBundle\Tests\App\Factory\TransportationFactory;
use Symfony\Component\BrowserKit\Cookie;

/**
 * A product deactivated while it is in a cart. The shopper must still open the cart, see which item is gone and
 * remove it, and must not be able to order it.
 *
 * Regression: GET /purchases/session was a 500 ("Entity of type Product for IDs id(1578) was not found").
 */
class PurchaseSessionHiddenProductTest extends ApiTestCase
{
    private Purchase $cart;
    private int $hiddenVariantId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client->disableReboot(); // a reboot between requests would lose the test's transaction
    }

    /** @dataProvider hiddenTables */
    public function testCartShowsTheHiddenItemAsUnavailable(string ...$tables): void
    {
        $this->createCartWithHidden(...$tables);

        $lines = $this->request('GET', '/purchases/session')['ProductVariants'];

        self::assertSame(['Visible', 'Hidden'], array_column(array_column(array_column($lines, 'ProductVariant'), 'product'), 'name'));
        self::assertSame([true, false], array_column($lines, 'available'));
    }

    /** @dataProvider hiddenTables */
    public function testTheRestOfTheCheckoutPageLoads(string ...$tables): void
    {
        $this->createCartWithHidden(...$tables);

        $this->request('GET', '/transportations');
        $this->request('GET', '/payment_types');
        self::assertSame([true, false], array_column($this->request('PATCH', '/purchases/session')['ProductVariants'], 'available'));
    }

    /** @dataProvider hiddenTables */
    public function testOrderWithAHiddenItemCannotBeRepeated(string ...$tables): void
    {
        $this->createCartWithHidden(...$tables);
        $cart = $this->reloadCart();

        self::assertFalse(self::getContainer()->get(ManagePurchase::class)->isPurchaseValid($cart));
    }

    /** @dataProvider hiddenTables */
    public function testHiddenItemCanBeRemoved(string ...$tables): void
    {
        $this->createCartWithHidden(...$tables);

        $this->request('PUT', "/shop/api/cart/add-{$this->hiddenVariantId}/amount-0");

        $lines = $this->request('GET', '/purchases/session')['ProductVariants'];
        self::assertSame(['Visible'], array_column(array_column(array_column($lines, 'ProductVariant'), 'product'), 'name'));
        self::assertSame([true], array_column($lines, 'available'));
    }

    public static function hiddenTables(): iterable
    {
        yield 'product' => ['product'];
        yield 'variant' => ['product_variant'];
        yield 'both' => ['product', 'product_variant'];
    }

    public function testCatalogStillHidesTheProduct(): void
    {
        $this->createCartWithHidden('product', 'product_variant');

        $this->reloadCart()->getProductVariants()->toArray();

        self::assertCount(1, $this->getEntityManager()->getRepository(ProductVariant::class)->findAll());
    }

    public function testVariantWithoutAnActiveFlagStaysAvailable(): void
    {
        // Shops that don't use the filter may never have set the flag
        $line = (new PurchaseProductVariant())
            ->setProductVariant((new ProductVariant())->setProduct(new Product()));

        self::assertTrue($line->isAvailable());
    }

    private function createCartWithHidden(string ...$tables): void
    {
        TransportationFactory::createOne();
        PaymentTypeFactory::createOne();
        $this->cart = PurchaseFactory::createOne(['client' => ClientFactory::createOne()])->object();
        $connection = $this->getEntityManager()->getConnection();
        // 1 is "in stock", the only one ManagePurchase::isPurchaseValid() accepts
        $connection->insert('availability', [
            'id' => 1, 'name' => 'In stock', 'description' => '', 'class' => '', 'is_purchasable' => 1, 'sequence' => 1,
        ]);
        foreach (['Visible', 'Hidden'] as $name) {
            $variant = ProductVariantFactory::createOne([
                'name' => $name, 'isActive' => true, 'product' => ProductFactory::createOne(['name' => $name]),
            ]);
            $this->hiddenVariantId = $variant->getId();
            $connection->update('product_variant', ['availability_id' => 1], ['id' => $variant->getId()]);
            $connection->insert('price', [
                'product_variant_id' => $variant->getId(), 'price' => 100, 'vat' => 21, 'minimal_amount' => 1, 'is_package' => 0,
                'valid_from' => '2020-01-01 00:00:00', 'created' => '2020-01-01 00:00:00',
            ]);
            // Plain SQL: adding a line through the ORM fires the storefront cart listeners, which need a session
            $connection->insert('purchase_product_variant', [
                'purchase_id' => $this->cart->getId(), 'product_variant_id' => $variant->getId(), 'amount' => 1,
            ]);
        }
        foreach ($tables as $table) {
            $id = $table === 'product' ? $variant->getProduct()->getId() : $variant->getId();
            $connection->update($table, ['is_active' => 0], ['id' => $id]);
        }

        $session = self::getContainer()->get('session.factory')->createSession();
        $session->set('purchase', $this->cart->getId());
        $session->save();
        $this->client->getCookieJar()->set(new Cookie($session->getName(), $session->getId()));
    }

    private function reloadCart(): Purchase
    {
        $this->getEntityManager()->clear();

        return $this->getEntityManager()->find(Purchase::class, $this->cart->getId());
    }

    private function request(string $method, string $uri): array
    {
        $this->getEntityManager()->clear();
        $this->client->request($method, $uri, [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/merge-patch+json',
        ], $method === 'PATCH' ? '{"Transportation": null}' : null);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }
}

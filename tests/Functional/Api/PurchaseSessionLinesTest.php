<?php

namespace Greendot\EshopBundle\Tests\Functional\Api;

use Doctrine\ORM\Events;
use Greendot\EshopBundle\Entity\Project\Colour;
use Greendot\EshopBundle\Entity\Project\Product;
use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\EventSubscriber\ParameterEventListener;
use Greendot\EshopBundle\Service\ListenerManager;
use Greendot\EshopBundle\Service\PurchaseLinesLoader;
use Greendot\EshopBundle\Tests\App\ApiTestCase;
use Greendot\EshopBundle\Tests\App\Factory\PaymentTypeFactory;
use Greendot\EshopBundle\Tests\App\Factory\ProductFactory;
use Greendot\EshopBundle\Tests\App\Factory\ProductVariantFactory;
use Greendot\EshopBundle\Tests\App\Factory\PurchaseFactory;
use Greendot\EshopBundle\Tests\App\Factory\TransportationFactory;
use Symfony\Component\BrowserKit\Cookie;

/**
 * The cart, the carriers and the payments all price every line, so a long cart must not cost more queries.
 */
class PurchaseSessionLinesTest extends ApiTestCase
{
    private const ADDED_LINES = 12;

    private Purchase $cart;
    private int $sizeGroup;
    private int $colourGroup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client->disableReboot(); // a reboot between requests would lose the test's transaction

        $this->cart = PurchaseFactory::createOne(['client' => null])->object();
        $this->addLines(2);

        $session = self::getContainer()->get('session.factory')->createSession();
        $session->set('purchase', $this->cart->getId());
        $session->save();
        $this->client->getCookieJar()->set(new Cookie($session->getName(), $session->getId()));
    }

    /** @dataProvider requests */
    public function testLongCartCostsNoMoreQueries(string $method, string $uri): void
    {
        $this->queriesOf($method, $uri); // the first request also warms caches up
        $short = $this->queriesOf($method, $uri);
        $this->addLines(self::ADDED_LINES);

        $long = $this->queriesOf($method, $uri);

        // Not "equal": prices are queried again when the clock moves to the next second during the request
        self::assertLessThan($short + self::ADDED_LINES, $long);
    }

    public static function requests(): iterable
    {
        yield 'cart' => ['GET', '/purchases/session'];
        yield 'cart change' => ['PATCH', '/purchases/session'];
        yield 'carriers' => ['GET', '/transportations'];
        yield 'payments' => ['GET', '/payment_types'];
    }

    public function testEveryLineShowsItsOwnDetailsAndPrice(): void
    {
        $lines = $this->json('/purchases/session')['ProductVariants'];

        self::assertCount(2, $lines);
        foreach ($lines as $i => $line) {
            $variant = $line['ProductVariant'];
            self::assertSame("variant-$i", $variant['name']);
            self::assertSame("variant-$i.jpg", $variant['upload']['path']);
            self::assertSame(["size-$i", '#FF0000'], array_column($variant['parameters'], 'data'));
            self::assertSame("product-$i", $variant['product']['name']);
            self::assertSame("product-$i.jpg", $variant['product']['upload']['path']);
            self::assertCount(2, $variant['product']['productUploadGroups']);
            self::assertSame(
                ['Size', 'Colour'],
                array_map(static fn (array $group) => $group['parameterGroup']['name'], $variant['product']['productParameterGroups']),
            );
            self::assertEquals(100 + $i, $line['calculatedPrices']['priceNoVat']);
        }
    }

    public function testColourNamesShowOnlyInShopsThatRegisterTheirListener(): void
    {
        $colourNames = fn () => array_map(
            static fn (array $line) => array_column($line['ProductVariant']['parameters'], 'colorName'),
            $this->json('/purchases/session')['ProductVariants'],
        );
        self::assertSame([[], []], $colourNames());

        $this->getEntityManager()->getEventManager()->addEventListener(
            Events::postLoad,
            new ParameterEventListener(
                $this->getEntityManager()->getRepository(Colour::class),
                self::getContainer()->get(ListenerManager::class),
            ),
        );

        self::assertSame([['Red'], ['Red']], $colourNames());
    }

    public function testLoadedProductsGetWhatTheirListenerSets(): void
    {
        $values = fn () => array_map(
            static fn (Product $product) => [
                $product->getCurrencySymbol(),
                $product->getAvailability()?->getName(),
                array_map(static fn (array $parameter) => [$parameter['name'], $parameter['data']], $product->getParameters()),
            ],
            $this->getEntityManager()->getRepository(Product::class)->findBy([], ['id' => 'ASC']),
        );
        $this->getEntityManager()->clear();
        $fromListener = $values();
        $this->getEntityManager()->clear();

        self::getContainer()->get(PurchaseLinesLoader::class)->load($this->reloadCart());

        self::assertSame(['€', 'In stock 0', [['Size', 'size-0'], ['Colour', '#FF0000']]], $fromListener[0]);
        self::assertSame($fromListener, $values());
    }

    public function testHiddenProductIsLeftAsItWas(): void
    {
        $this->getEntityManager()->clear();
        $productId = $this->reloadCart()->getProductVariants()->first()->getProductVariant()->getProduct()->getId();
        $this->getEntityManager()->getConnection()->executeStatement('UPDATE product SET is_active = 0 WHERE id = ?', [$productId]);
        $this->getEntityManager()->clear();

        $cart = $this->reloadCart();
        self::getContainer()->get(PurchaseLinesLoader::class)->load($cart);

        $product = $cart->getProductVariants()->first()->getProductVariant()->getProduct();
        self::assertSame($productId, $product->getId());
        self::assertTrue($this->getEntityManager()->isUninitializedObject($product));
        self::assertSame('product-1', $cart->getProductVariants()->last()->getProductVariant()->getProduct()->getName());
    }

    private function queriesOf(string $method, string $uri): int
    {
        $this->getEntityManager()->clear();
        $count = fn () => (int) $this->getEntityManager()->getConnection()
            ->executeQuery("SHOW SESSION STATUS LIKE 'Questions'")->fetchAssociative()['Value'];

        $before = $count();
        $this->client->request($method, $uri, [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/merge-patch+json',
        ], $method === 'PATCH' ? '{"Transportation": null}' : null);
        self::assertResponseIsSuccessful();

        return $count() - $before;
    }

    private function json(string $uri): array
    {
        $this->getEntityManager()->clear();
        $this->client->request('GET', $uri, [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function reloadCart(): Purchase
    {
        return $this->getEntityManager()->find(Purchase::class, $this->cart->getId());
    }

    private function addLines(int $count): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $first = (int) $connection->fetchOne('SELECT COUNT(*) FROM purchase_product_variant');
        if ($first === 0) {
            TransportationFactory::createMany(2);
            PaymentTypeFactory::createMany(2);
            $this->sizeGroup = $this->insert('parameter_group', ['name' => 'Size']);
            $format = $this->insert('parameter_group_format', ['name' => 'color']);
            $this->colourGroup = $this->insert('parameter_group', ['name' => 'Colour', 'parameter_group_format_id' => $format]);
            $this->insert('colour', ['name' => 'Red', 'hex' => '#ff0000', 'sequence' => 1]);
        }

        for ($i = $first; $i < $first + $count; ++$i) {
            $product = ProductFactory::createOne(['name' => "product-$i"])->getId();
            $variant = ProductVariantFactory::createOne(['name' => "variant-$i", 'isActive' => true, 'product' => ProductFactory::find($product)])->getId();
            $connection->update('product', ['upload_id' => $this->upload("product-$i.jpg")], ['id' => $product]);
            $connection->update('product_variant', [
                'upload_id' => $this->upload("variant-$i.jpg"),
                'availability_id' => $this->insert('availability', [
                    'name' => "In stock $i", 'description' => '', 'class' => '', 'is_purchasable' => 1, 'sequence' => 1,
                ]),
            ], ['id' => $variant]);
            foreach ([$this->sizeGroup => "size-$i", $this->colourGroup => '#FF0000'] as $group => $data) {
                $this->insert('parameter', ['data' => $data, 'parameter_group_id' => $group, 'product_variant_id' => $variant]);
                $this->insert('product_parameter_group', ['is_variant' => 1, 'product_id' => $product, 'parameter_group_id' => $group]);
                $this->insert('product_upload_group', ['product_id' => $product]);
            }
            $this->insert('price', [
                'product_variant_id' => $variant, 'price' => 100 + $i, 'vat' => 21, 'minimal_amount' => 1, 'is_package' => 0,
                'valid_from' => '2020-01-01 00:00:00', 'created' => '2020-01-01 00:00:00',
            ]);
            $this->insert('purchase_product_variant', [
                'purchase_id' => $this->cart->getId(), 'product_variant_id' => $variant, 'amount' => 1,
            ]);
        }
    }

    private function upload(string $path): int
    {
        return $this->insert('upload', [
            'name' => $path, 'extension' => 'jpg', 'created' => '2020-01-01 00:00:00', 'path' => $path,
            'original_name' => $path, 'restriction' => 0,
        ]);
    }

    private function insert(string $table, array $values): int
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->insert($table, $values);

        return (int) $connection->lastInsertId();
    }
}

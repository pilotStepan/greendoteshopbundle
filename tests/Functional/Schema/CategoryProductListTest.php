<?php

namespace Greendot\EshopBundle\Tests\Functional\Schema;

use Gedmo\Translatable\TranslatableListener;
use Greendot\EshopBundle\Entity\Project\Category;
use Greendot\EshopBundle\Entity\Project\Parameter;
use Greendot\EshopBundle\Entity\Project\Product;
use Greendot\EshopBundle\Entity\Project\ProductVariant;
use Greendot\EshopBundle\Entity\Project\Review;
use Greendot\EshopBundle\Repository\Project\ProductRepository;
use Greendot\EshopBundle\Schema\Builder\ProductSchemaBuilder;
use Greendot\EshopBundle\Schema\Context\ItemListSchemaContext;
use Greendot\EshopBundle\Schema\Provider\CatalogCategorySchemaProvider;
use Greendot\EshopBundle\Service\ProductListLoader;
use Greendot\EshopBundle\Tests\App\ApiTestCase;
use Greendot\EshopBundle\Tests\App\Factory\CurrencyFactory;
use Greendot\EshopBundle\Tests\App\Factory\ProductFactory;
use Greendot\EshopBundle\Tests\App\Factory\ProductVariantFactory;
use Greendot\EshopBundle\Tests\App\Factory\ReviewFactory;
use Symfony\Component\HttpFoundation\Request;

/**
 * The structured data of a category lists up to 30 products with all their variants, so it must not query per product.
 */
class CategoryProductListTest extends ApiTestCase
{
    private int $categoryId;
    private int $producerId;
    private int $sizeGroupId;
    private int $availabilityId;

    protected function setUp(): void
    {
        parent::setUp();

        // As on a page, where the session says which currency to use; otherwise the default one is queried every time
        $session = self::getContainer()->get('session.factory')->createSession();
        $session->set('selectedCurrencyId', CurrencyFactory::createOne()->getId());
        $request = new Request();
        $request->setSession($session);
        self::getContainer()->get('request_stack')->push($request);

        $type = $this->insert('category_type', ['id' => 3, 'name' => 'Subcategory', 'template' => '', 'controller_name' => 'shop_category']);
        $this->categoryId = $this->insert('p_category', [
            'name' => 'Mats', 'slug' => 'mats', 'category_type_id' => $type, 'is_active' => 1, 'sequence' => 1,
        ]);
        $this->producerId = $this->insert('producer', ['name' => 'Maker', 'title' => '', 'menu_name' => '', 'slug' => 'maker', 'description' => '', 'html' => '']);
        $this->sizeGroupId = $this->insert('parameter_group', ['name' => 'Velikost']);
        $this->availabilityId = $this->insert('availability', [
            'name' => 'In stock', 'description' => '', 'class' => '', 'is_purchasable' => 1, 'sequence' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        $this->useLocale('cs');
        parent::tearDown();
    }

    /** @dataProvider locales */
    public function testLongerListCostsNoMoreQueries(string $locale): void
    {
        $this->addProducts(2);
        $this->useLocale($locale);
        $this->queriesOfList(); // also warms caches up
        $short = $this->queriesOfList();
        $this->useLocale('cs'); // otherwise Gedmo saves the texts of new products as translations
        $this->addProducts(10);
        $this->useLocale($locale);

        // Not "equal": prices are queried again when the clock moves to the next second
        self::assertLessThan($short + 10, $this->queriesOfList());
    }

    /** @dataProvider locales */
    public function testListIsTheSameAsWhenEveryProductLoadsOnItsOwn(string $locale): void
    {
        $this->addProducts(4);
        $this->useLocale($locale);

        $list = $this->listOf(self::getContainer()->get(CatalogCategorySchemaProvider::class));

        // Shops whose subclass passes only these two arguments to the constructor still work, one by one
        self::assertSame($list, $this->listOf(new CatalogCategorySchemaProvider(
            self::getContainer()->get(ProductRepository::class),
            self::getContainer()->get(ProductSchemaBuilder::class),
        )));
        self::assertCount(4, $list['itemListElement']);
        $items = [];
        foreach ($list['itemListElement'] as $element) {
            $items[$element['item']['name']] = $element['item'];
        }
        $prefix = $locale === 'cs' ? 'product' : 'sk-product';
        $single = $items[$prefix === 'product' ? 'variant-0-0' : 'sk-variant-0-0'];
        self::assertSame('Maker', $single['brand']['name']);
        self::assertStringEndsWith('variant-0-0.jpg', $single['image']);
        self::assertSame($locale === 'cs' ? 'size-0' : 'sk-size-0', $single['size']);
        self::assertSame('https://schema.org/InStock', $single['offers']['availability']);
        self::assertArrayNotHasKey('aggregateRating', $single);
        $group = $items["$prefix-1"];
        self::assertCount(2, $group['hasVariant']);
        self::assertGreaterThan($group['offers']['lowPrice'], $group['offers']['highPrice']);
        self::assertEquals(['@type' => 'AggregateRating', 'ratingValue' => 3.33, 'reviewCount' => 3], $group['aggregateRating']);
    }

    public static function locales(): iterable
    {
        yield 'default language' => ['cs'];
        yield 'translated language' => ['sk'];
    }

    public function testTranslationsAreNotSavedAsTheProductsOwnTexts(): void
    {
        $this->addProducts(1);
        $this->useLocale('sk');
        $this->listOf(self::getContainer()->get(CatalogCategorySchemaProvider::class));

        $product = $this->getEntityManager()->getRepository(Product::class)->findOneBy([]);
        self::assertSame('sk-product-0', $product->getName());
        $unitOfWork = $this->getEntityManager()->getUnitOfWork();
        $unitOfWork->computeChangeSets();
        self::assertSame([], $unitOfWork->getScheduledEntityUpdates());
    }

    public function testRatingsAreCountedAgainAfterAReviewIsAdded(): void
    {
        $this->addProducts(1);
        $this->listOf(self::getContainer()->get(CatalogCategorySchemaProvider::class));
        $product = $this->getEntityManager()->getRepository(Product::class)->findOneBy([]);
        $reviews = $this->getEntityManager()->getRepository(Review::class);
        self::assertSame(0, $reviews->getReviewCountForProduct($product));

        ReviewFactory::createOne(['product' => $product, 'stars' => 4]);

        self::assertSame(1, $reviews->getReviewCountForProduct($product));
        self::assertSame(4.0, $reviews->getAvgRatingValueForProduct($product));
    }

    public function testProductWithoutASlugIsLeftOut(): void
    {
        $this->addProducts(3);
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO ext_translations (locale, object_class, field, foreign_key, content)
             SELECT 'sk', ?, 'slug', id, '' FROM product WHERE name = 'product-1'",
            [Product::class],
        );
        $this->useLocale('sk');

        $list = $this->listOf(self::getContainer()->get(CatalogCategorySchemaProvider::class));

        // It has no page to link to, and generating its URL would fail the whole category page
        self::assertSame([1, 2], array_column($list['itemListElement'], 'position'));
    }

    public function testNoProducts(): void
    {
        self::assertSame([], self::getContainer()->get(ProductListLoader::class)->load(static fn () => []));
    }

    private function useLocale(string $locale): void
    {
        self::getContainer()->get(TranslatableListener::class)->setTranslatableLocale($locale);
    }

    private function listOf(CatalogCategorySchemaProvider $provider): array
    {
        $this->getEntityManager()->clear();
        $category = $this->getEntityManager()->find(Category::class, $this->categoryId);

        return json_decode(json_encode($provider->provide(new ItemListSchemaContext($category, 1, 30))), true);
    }

    private function queriesOfList(): int
    {
        $count = fn () => (int) $this->getEntityManager()->getConnection()
            ->executeQuery("SHOW SESSION STATUS LIKE 'Questions'")->fetchAssociative()['Value'];

        $before = $count();
        $this->listOf(self::getContainer()->get(CatalogCategorySchemaProvider::class));

        return $count() - $before;
    }

    /** Every other product has two variants and three reviews */
    private function addProducts(int $count): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $first = (int) $connection->fetchOne('SELECT COUNT(*) FROM category_product');
        for ($i = $first; $i < $first + $count; ++$i) {
            $product = ProductFactory::createOne(['name' => "product-$i"])->getId();
            $connection->update('product', ['producer_id' => $this->producerId], ['id' => $product]);
            $this->translate(Product::class, $product, 'name', "sk-product-$i");
            $this->insert('category_product', ['category_id' => $this->categoryId, 'product_id' => $product, 'sequence' => $i]);
            for ($j = 0; $j <= $i % 2; ++$j) {
                $this->addVariant($product, "$i-$j", $i, 100 + $i + 10 * $j);
            }
            if ($i % 2) {
                foreach ([5, 3, 2] as $stars) {
                    ReviewFactory::createOne(['product' => ProductFactory::find($product), 'stars' => $stars]);
                }
                ReviewFactory::createOne(['product' => ProductFactory::find($product), 'stars' => 1, 'isApproved' => false]);
            }
        }
    }

    private function addVariant(int $product, string $name, int $size, int $price): void
    {
        $upload = $this->insert('upload', [
            'name' => $name, 'extension' => 'jpg', 'created' => '2020-01-01 00:00:00', 'path' => "variant-$name.jpg",
            'original_name' => $name, 'restriction' => 0,
        ]);
        $variant = ProductVariantFactory::createOne(['name' => "variant-$name", 'isActive' => true, 'product' => ProductFactory::find($product)]);
        $this->getEntityManager()->getConnection()->update(
            'product_variant',
            ['upload_id' => $upload, 'availability_id' => $this->availabilityId],
            ['id' => $variant->getId()],
        );
        $this->translate(ProductVariant::class, $variant->getId(), 'name', "sk-variant-$name");
        $parameter = $this->insert('parameter', [
            'data' => "size-$size", 'parameter_group_id' => $this->sizeGroupId, 'product_variant_id' => $variant->getId(),
        ]);
        $this->translate(Parameter::class, $parameter, 'data', "sk-size-$size");
        $this->insert('price', [
            'product_variant_id' => $variant->getId(), 'price' => $price, 'vat' => 21, 'minimal_amount' => 1, 'is_package' => 0,
            'valid_from' => '2020-01-01 00:00:00', 'created' => '2020-01-01 00:00:00',
        ]);
    }

    /** @param class-string $class */
    private function translate(string $class, int $id, string $field, string $content): void
    {
        $this->insert('ext_translations', [
            'locale' => 'sk', 'object_class' => $this->getEntityManager()->getClassMetadata($class)->getName(),
            'field' => $field, 'foreign_key' => $id, 'content' => $content,
        ]);
    }

    private function insert(string $table, array $row): int
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->insert($table, $row);

        return (int) $connection->lastInsertId();
    }
}

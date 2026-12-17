<?php

namespace Greendot\EshopBundle\Tests\Functional\Schema;

use Gedmo\Translatable\TranslatableListener;
use Greendot\EshopBundle\Entity\Project\Parameter;
use Greendot\EshopBundle\Entity\Project\Product;
use Greendot\EshopBundle\Entity\Project\ProductVariant;
use Greendot\EshopBundle\Schema\Builder\ProductSchemaBuilder;
use Greendot\EshopBundle\Service\ProductPageLoader;
use Greendot\EshopBundle\Tests\App\ApiTestCase;
use Greendot\EshopBundle\Tests\App\Factory\CurrencyFactory;
use Greendot\EshopBundle\Tests\App\Factory\ProductFactory;
use Greendot\EshopBundle\Tests\App\Factory\ProductVariantFactory;
use Symfony\Component\HttpFoundation\Request;

/**
 * The structured data of a product page shows all variants and related products, so neither may add queries.
 */
class ProductPageTest extends ApiTestCase
{
    private int $productId;
    private int $relatedTypeId;
    private int $sizeGroupId;

    protected function setUp(): void
    {
        parent::setUp();

        // As on a page, where the session says which currency to use; otherwise the default one is queried every time
        $session = self::getContainer()->get('session.factory')->createSession();
        $session->set('selectedCurrencyId', CurrencyFactory::createOne()->getId());
        $request = new Request();
        $request->setSession($session);
        self::getContainer()->get('request_stack')->push($request);

        $this->relatedTypeId = $this->insert('product_product_type', ['name' => 'RELATED', 'description' => '']);
        $this->sizeGroupId = $this->insert('parameter_group', ['name' => 'Velikost']);
        $this->productId = ProductFactory::createOne(['name' => 'product'])->getId();
    }

    protected function tearDown(): void
    {
        $this->useLocale('cs');
        parent::tearDown();
    }

    /** @dataProvider locales */
    public function testMoreVariantsAndRelatedProductsCostNoMoreQueries(string $locale): void
    {
        $this->add(2);
        $this->useLocale($locale);
        $this->queriesOfPage(); // also warms caches up
        $short = $this->queriesOfPage();
        $this->useLocale('cs'); // otherwise Gedmo saves the texts of new products as translations
        $this->add(10);
        $this->useLocale($locale);

        // Not "equal": prices are queried again when the clock moves to the next second
        self::assertLessThan($short + 10, $this->queriesOfPage());
    }

    /** @dataProvider locales */
    public function testPageIsTheSameAsWhenEverythingLoadsOnItsOwn(string $locale): void
    {
        $this->add(3);
        $this->useLocale($locale);

        $page = $this->page(true);

        self::assertSame($this->page(false), $page);
        self::assertSame($locale === 'cs' ? 'variant-0' : 'sk-variant-0', $page['variants'][0]['name']);
        self::assertSame($locale === 'cs' ? 'size-0' : 'sk-size-0', $page['variants'][0]['size']);
        self::assertEquals(121, $page['variants'][0]['offers']['price']);
        self::assertCount(3, $page['related']['isSimilarTo']);
    }

    public static function locales(): iterable
    {
        yield 'default language' => ['cs'];
        yield 'translated language' => ['sk'];
    }

    private function page(bool $together): array
    {
        $this->getEntityManager()->clear();
        $product = $this->getEntityManager()->find(Product::class, $this->productId);
        if ($together) {
            self::getContainer()->get(ProductPageLoader::class)->load($product);
        }
        $builder = self::getContainer()->get(ProductSchemaBuilder::class);

        return json_decode(json_encode([
            'variants' => array_map($builder->buildVariantReference(...), $product->getProductVariants()->getValues()),
            'related' => $builder->forProduct($product)->withProductRelationships()->build(),
        ]), true);
    }

    private function queriesOfPage(): int
    {
        $count = fn () => (int) $this->getEntityManager()->getConnection()
            ->executeQuery("SHOW SESSION STATUS LIKE 'Questions'")->fetchAssociative()['Value'];

        $before = $count();
        $this->page(true);

        return $count() - $before;
    }

    private function add(int $count): void
    {
        $first = (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM product_product');
        for ($i = $first; $i < $first + $count; ++$i) {
            $variant = ProductVariantFactory::createOne([
                'name' => "variant-$i", 'isActive' => true, 'product' => ProductFactory::find($this->productId),
            ])->getId();
            $this->translate(ProductVariant::class, $variant, 'name', "sk-variant-$i");
            $parameter = $this->insert('parameter', [
                'data' => "size-$i", 'parameter_group_id' => $this->sizeGroupId, 'product_variant_id' => $variant,
            ]);
            $this->translate(Parameter::class, $parameter, 'data', "sk-size-$i");
            $this->insert('price', [
                'product_variant_id' => $variant, 'price' => 100 + $i, 'vat' => 21, 'minimal_amount' => 1, 'is_package' => 0,
                'valid_from' => '2020-01-01 00:00:00', 'created' => '2020-01-01 00:00:00',
            ]);

            $related = ProductFactory::createOne(['name' => "related-$i"])->getId();
            $this->translate(Product::class, $related, 'name', "sk-related-$i");
            $this->insert('product_product', [
                'parent_product_id' => $this->productId, 'children_product_id' => $related,
                'product_product_type_id' => $this->relatedTypeId, 'sequence' => $i, 'discount' => 0,
            ]);
        }
    }

    private function useLocale(string $locale): void
    {
        self::getContainer()->get(TranslatableListener::class)->setTranslatableLocale($locale);
    }

    /** @param class-string $class */
    private function translate(string $class, int $id, string $field, string $content): void
    {
        $this->insert('ext_translations', [
            'locale' => 'sk', 'object_class' => $class, 'field' => $field, 'foreign_key' => $id, 'content' => $content,
        ]);
    }

    private function insert(string $table, array $row): int
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->insert($table, $row);

        return (int) $connection->lastInsertId();
    }
}

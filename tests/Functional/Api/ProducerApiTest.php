<?php

namespace Greendot\EshopBundle\Tests\Functional\Api;

use Greendot\EshopBundle\Entity\Project\Category;
use Greendot\EshopBundle\Entity\Project\CategoryCategory;
use Greendot\EshopBundle\Entity\Project\CategoryProduct;
use Greendot\EshopBundle\Entity\Project\Producer;
use Greendot\EshopBundle\Tests\App\ApiTestCase;
use Greendot\EshopBundle\Tests\App\Factory\ProducerFactory;
use Greendot\EshopBundle\Tests\App\Factory\ProductFactory;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /producers?category_id=, see ProducerCategoryFilter.
 */
class ProducerApiTest extends ApiTestCase
{
    public function testCategoryFilterKeepsProducersWithAnActiveProductInTheCategoryOrBelowIt(): void
    {
        $parent = $this->category();
        $child = $this->category($parent);
        $other = $this->category();

        $inParent = $this->producer();
        $this->product($inParent, [$parent]);
        $inChild = $this->producer();
        $this->product($inChild, [$child]);
        $elsewhere = $this->producer();
        $this->product($elsewhere, [$other]);
        $inactiveOnly = $this->producer();
        $this->product($inactiveOnly, [$parent], isActive: false);
        $this->producer(); // without products
        $this->product(null, [$parent]); // a product without a producer
        $this->getEntityManager()->flush();

        $this->assertSame([$inParent->getId(), $inChild->getId()], $this->producerIds($parent));
    }

    public function testProducerIsListedOnceHoweverManyProductsAndCategoriesMatch(): void
    {
        $parent = $this->category();
        $child = $this->category($parent);
        $producer = $this->producer();
        $this->product($producer, [$parent, $child]);
        $this->product($producer, [$parent, $child]);
        $this->getEntityManager()->flush();

        $this->assertSame([$producer->getId()], $this->producerIds($parent));
    }

    /**
     * Joining the products makes API Platform repeat the joins in an IN subquery and keep the originals, so MariaDB
     * pairs the producer's products with themselves. That took minutes with a few thousand products.
     */
    public function testCategoryFilterReadsTheProductsOncePerQuery(): void
    {
        $category = $this->category();
        $this->product($this->producer(), [$category]);
        $this->getEntityManager()->flush();

        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        $queries->reset();
        $this->producerIds($category);

        $filtered = array_filter(
            array_column($queries->getData()['default'], 'sql'),
            static fn (string $sql): bool => str_contains($sql, 'FROM producer') && str_contains($sql, 'category_product'),
        );
        $this->assertNotEmpty($filtered);
        foreach ($filtered as $sql) {
            $this->assertSame(1, preg_match_all('/\bcategory_product\b/', $sql), $sql);
        }
    }

    /**
     * @return list<int>
     */
    private function producerIds(Category $category): array
    {
        $this->client->request('GET', '/producers?category_id=' . $category->getId(), [], [], ['HTTP_ACCEPT' => 'application/json']);
        $this->assertResponseStatusCodeSame(Response::HTTP_OK);

        return array_column(json_decode((string)$this->client->getResponse()->getContent(), true), 'id');
    }

    private function category(?Category $parent = null): Category
    {
        $category = (new Category())->setName('category')->setIsActive(true);
        $this->getEntityManager()->persist($category);

        if ($parent !== null) {
            $this->getEntityManager()->persist((new CategoryCategory())->setCategorySuper($parent)->setCategorySub($category)->setSequence(0)->setIsMenuItem(false));
        }

        return $category;
    }

    private function producer(): Producer
    {
        return ProducerFactory::createOne()->object();
    }

    /**
     * @param list<Category> $categories
     */
    private function product(?Producer $producer, array $categories, bool $isActive = true): void
    {
        $product = ProductFactory::createOne(['producer' => $producer, 'isActive' => $isActive])->object();
        foreach ($categories as $category) {
            $this->getEntityManager()->persist((new CategoryProduct())->setCategory($category)->setProduct($product));
        }
    }
}

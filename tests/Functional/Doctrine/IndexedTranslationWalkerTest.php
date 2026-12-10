<?php

namespace Greendot\EshopBundle\Tests\Functional\Doctrine;

use Doctrine\ORM\Query;
use Gedmo\Translatable\Entity\Translation;
use Gedmo\Translatable\TranslatableListener;
use Greendot\EshopBundle\Doctrine\IndexedTranslationWalker;
use Greendot\EshopBundle\Entity\Project\Product;
use Greendot\EshopBundle\Tests\App\ApiTestCase;
use Greendot\EshopBundle\Tests\App\Factory\ProductFactory;

/**
 * Gedmo's walker joins ext_translations on `foreign_key = <int id>`: a VARCHAR compared to an INT, which
 * MariaDB evaluates as numbers, so it scans the whole table once per translated field.
 * IndexedTranslationWalker casts the id so the join can use lookup_unique_idx.
 */
class IndexedTranslationWalkerTest extends ApiTestCase
{
    public function testTranslatesThroughIndexedJoins(): void
    {
        $product = ProductFactory::createOne(['name' => 'Lens', 'slug' => 'lens'])->object();
        $this->translate($product, 'name', 'Soczewka');
        $this->getEntityManager()->flush();
        $this->getEntityManager()->clear();

        $query = $this->translatedProductQuery($product->getId(), 'pl');
        $sql = $query->getSQL();

        $this->assertDoesNotMatchRegularExpression('/\.foreign_key = \w+\.id\b/', $sql);
        $this->assertStringContainsString('.foreign_key = CAST(', $sql);

        /** @var Product $translated */
        $translated = $query->getSingleResult();
        $this->assertSame('Soczewka', $translated->getName());
        $this->assertSame('lens', $translated->getSlug(), 'an untranslated field falls back to the original value');

        foreach ($this->explain($query) as $row) {
            if ($row['table'] !== 'p0_') {
                $this->assertSame('lookup_unique_idx', $row['key'], sprintf('ext_translations join %s must use the index', $row['table']));
            }
        }
    }

    private function translatedProductQuery(int $productId, string $locale): Query
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('p')
            ->from(Product::class, 'p')
            ->where('p.id = :id')
            ->setParameter('id', $productId)
            ->getQuery()
            ->setHint(Query::HINT_CUSTOM_OUTPUT_WALKER, IndexedTranslationWalker::class)
            ->setHint(TranslatableListener::HINT_TRANSLATABLE_LOCALE, $locale);
    }

    private function translate(Product $product, string $field, string $content): void
    {
        $translation = (new Translation())
            ->setLocale('pl')
            ->setObjectClass(Product::class)
            ->setField($field)
            ->setForeignKey((string) $product->getId())
            ->setContent($content);
        $this->getEntityManager()->persist($translation);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function explain(Query $query): array
    {
        $parameter = $query->getParameter('id');
        $this->assertNotNull($parameter);

        return $this->getEntityManager()->getConnection()
            ->executeQuery('EXPLAIN ' . $query->getSQL(), [$parameter->getValue()])
            ->fetchAllAssociative();
    }
}

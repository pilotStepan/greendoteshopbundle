<?php

namespace Greendot\EshopBundle\Tests\Functional\Repository;

use Gedmo\Translatable\TranslatableListener;
use Greendot\EshopBundle\Entity\Project\Category;
use Greendot\EshopBundle\Tests\App\ApiTestCase;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * A category list joins its translations, so TranslatableListener must not query them again for every category.
 */
class TranslatedResultTest extends ApiTestCase
{
    private int $parentId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parentId = $this->insert('p_category', ['name' => 'Parent', 'slug' => 'parent', 'is_active' => 1]);
    }

    protected function tearDown(): void
    {
        $this->useLocale('cs');
        parent::tearDown();
    }

    public function testMoreCategoriesCostNoMoreQueries(): void
    {
        $this->useLocale('sk');
        $this->addSubcategories(2);
        $this->subcategories(); // Doctrine caches the parsed query, as in production
        $short = $this->queriesOf($this->subcategories(...));
        $this->addSubcategories(5);

        self::assertSame($short, $this->queriesOf($this->subcategories(...)));
    }

    public function testCategoriesAreTranslated(): void
    {
        $this->useLocale('sk');
        $this->addSubcategories(2);
        $names = fn () => array_map(static fn (Category $category) => $category->getName(), $this->subcategories());

        self::assertSame(['sk-0', 'sk-1'], $names());
        self::assertSame(['sk-0', 'sk-1'], $names(), 'from the cached query');
        self::assertSame('cs-0', $this->subcategories()[0]->getDescription(), 'a missing translation falls back');

        $this->useLocale('cs');
        self::assertSame(['cs-0', 'cs-1'], $names());
    }

    public function testPropertyInAnotherLocale(): void
    {
        $this->addSubcategories(1);
        $repository = $this->getEntityManager()->getRepository(Category::class);
        $category = $this->subcategories()[0];

        self::assertSame('sk-0', $repository->findPropertyInLocale($category, 'name', 'sk'));
        self::assertSame('cs-0', $repository->findPropertyInLocale($category, 'name', 'cs'), 'the default language has no translation row');
        self::assertSame('cs-0', $repository->findPropertyInLocale($category, 'slug', 'sk'), 'a missing translation falls back');
    }

    /** @return Category[] */
    private function subcategories(): array
    {
        $this->getEntityManager()->clear();

        return $this->getEntityManager()->getRepository(Category::class)->getSubcategories($this->parentId);
    }

    private function queriesOf(callable $action): int
    {
        $count = fn () => (int) $this->getEntityManager()->getConnection()
            ->executeQuery("SHOW SESSION STATUS LIKE 'Questions'")->fetchAssociative()['Value'];

        $before = $count();
        $action();

        return $count() - $before;
    }

    private function useLocale(string $locale): void
    {
        self::getContainer()->get(TranslatableListener::class)->setTranslatableLocale($locale);
        self::getContainer()->get(LocaleSwitcher::class)->setLocale($locale);
    }

    private function addSubcategories(int $count): void
    {
        $first = (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM p_category') - 1;
        for ($i = $first; $i < $first + $count; ++$i) {
            $id = $this->insert('p_category', ['name' => "cs-$i", 'slug' => "cs-$i", 'description' => "cs-$i", 'is_active' => 1]);
            $this->insert('p_category_category', ['category_super_id' => $this->parentId, 'category_sub_id' => $id, 'sequence' => $i, 'is_menu_item' => 0]);
            $this->insert('ext_translations', [
                'locale' => 'sk', 'object_class' => Category::class, 'field' => 'name', 'foreign_key' => $id, 'content' => "sk-$i",
            ]);
        }
    }

    private function insert(string $table, array $row): int
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->insert($table, $row);

        return (int) $connection->lastInsertId();
    }
}

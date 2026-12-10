<?php

namespace Greendot\EshopBundle\Repository\Project;

use Greendot\EshopBundle\Entity\Project\Category;
use Greendot\EshopBundle\Entity\Project\Product;
use Greendot\EshopBundle\Entity\Project\ProductVariant;
use Greendot\EshopBundle\Entity\Project\Upload;
use Greendot\EshopBundle\Enum\UploadGroupTypeEnum;
use Greendot\EshopBundle\Repository\HintedRepositoryBase;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Greendot\EshopBundle\Doctrine\IndexedTranslationWalker;
use Gedmo\Translatable\TranslatableListener;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Translation\LocaleSwitcher;
use Greendot\EshopBundle\Entity\Project\UploadGroup;
use Greendot\EshopBundle\Entity\Project\UploadType;

/**
 * @method Upload|null find($id, $lockMode = null, $lockVersion = null)
 * @method Upload|null findOneBy(array $criteria, array $orderBy = null)
 * @method Upload[]    findAll()
 * @method Upload[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class UploadRepository extends HintedRepositoryBase
{
    public function __construct(ManagerRegistry $registry, private UploadGroupRepository $uploadGroupRepository, LocaleSwitcher $localeSwitcher)
    {
        parent::__construct($registry, Upload::class, $localeSwitcher);
    }

    public function save(Upload $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(Upload $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function findUploadsForProductQB(int $productId, QueryBuilder $qb): QueryBuilder
    {
        $alias = $qb->getRootAliases()[0];

        $qb
            ->innerJoin($alias . '.uploadGroup', 'ug')
            ->leftJoin('ug.productUploadGroups', 'pug')
            ->leftJoin('pug.Product', 'p')
            // ->leftJoin('ug.productVariantUploadGroups', 'pvug')
            // ->leftJoin('pvug.ProductVariant', 'pv')
            // ->leftJoin('pv.product', 'pvp')
            ->andWhere('p.id = :productId')
            ->setParameter('productId', $productId);

        return $qb;
    }
    public function findUploadsForProductVariantQB(int $variantId, QueryBuilder $qb): QueryBuilder
    {
        $alias = $qb->getRootAliases()[0];

        $qb
            ->innerJoin($alias . '.uploadGroup', 'ug')
            ->leftJoin('ug.productVariantUploadGroups', 'pvug')
            ->leftJoin('pvug.ProductVariant', 'pv')
            ->andWhere('pv.id = :variantId')
            ->setParameter('variantId', $variantId);

        return $qb;
    }

    public function getUploadForProduct(Product $product)
    {
        $uploadGroups = $this->uploadGroupRepository->getAllUploadGroupsForProduct($product);

        $query = $this->createQueryBuilder('u')
            //must be distinct path, because the llg api has the same image for multiple variants, so it doesn't look weird when printing the result, also helps avoid printing unwanted duplicates
            ->select('DISTINCT u.path')
            ->addSelect('u.name')
            ->andWhere('u.uploadGroup in (:uploadGroups)')->setParameter('uploadGroups', $uploadGroups)
            ->getQuery();

        return $this->hintQuery($query)->getResult();
    }

    /**
     * @param Category|int $category
     * @param int|null $uploadGroupType
     * @return Upload[]
     */
    public function getCategoryUploads(Category|int $category, ?int $uploadGroupType = null, UploadType|int|null $uploadType = null, bool $excludeThumbnail = true): array
    {
        if (!$category instanceof Category) {
            $category = $this->getEntityManager()->getRepository(Category::class)->find($category);
        }
        $categoryUploadGroups = $this->getEntityManager()->getRepository(UploadGroup::class)->getCategoryUploadGroup($category, $uploadGroupType);
        if (!$categoryUploadGroups or count($categoryUploadGroups) < 1) {
            return [];
        }

        if ($uploadType and $uploadType instanceof UploadType){
            $uploadType = $uploadType->getId();
        }


        $qb = $this->createQueryBuilder('u')
            ->andWhere('u.uploadGroup in (:category_upload_groups)')
            ->setParameter('category_upload_groups', $categoryUploadGroups);

        if ($excludeThumbnail and $category?->getUpload()?->getPath()) {
            $qb->andWhere('u.id != :upload')
                ->setParameter('upload', $category->getUpload()->getId());
        }

        if ($uploadType){
            $qb->andWhere('u.uploadType = :upload_type')
                ->setParameter('upload_type', $uploadType);
        }

        return $qb->getQuery()->getResult();
    }

    public function getProductUploads(Product $product, bool $includeVariants = false, ?int $uploadGroupType = 0): array
    {
        $uploadGroups = $this->getEntityManager()->getRepository(UploadGroup::class)->getAllUploadGroupsForProduct($product, $includeVariants, $uploadGroupType);
        $qb = $this->createQueryBuilder('u');
        if ($product?->getUpload()?->getId()) {
            $qb->andWhere('u.id != :thumbnail')
                ->setParameter('thumbnail', $product->getUpload()->getId());
        }
        $qb->andWhere('u.uploadGroup in (:uploadGroups)')
            ->setParameter('uploadGroups', $uploadGroups);
        return $qb->getQuery()->getResult();
    }

    public function getProductWithVariantsUploadsQB(int $productId, QueryBuilder $qb): QueryBuilder
    {

        $alias = $qb->getRootAliases()[0];

        $qb ->innerJoin($alias . '.uploadGroup', 'ug')
            ->leftJoin('ug.productUploadGroups', 'pug')
            ->leftJoin('pug.Product', 'p')
            ->leftJoin('ug.productVariantUploadGroups', 'pvug')
            ->leftJoin('pvug.ProductVariant', 'pv')
            ->leftJoin('pv.product', 'pvp')
            ->andWhere('(p.id = :productId OR pvp.id = :productId)')
            ->setParameter('productId', $productId);

        return $qb;
    }

    /**
     * @param string|null $locale translate name/title/path into this locale (in SQL, so it also works on stateless
     *                            requests, where the Gedmo listener is not synced to the request locale)
     */
    public function getProductWithVariantsUploads(int $productId, ?string $locale = null) : array
    {
        $query = $this->createQueryBuilder('u')
            ->addSelect('ug', 'pvug', 'pv')
            ->innerJoin('u.uploadGroup', 'ug')
            ->leftJoin('ug.productUploadGroups', 'pug')
            ->leftJoin('pug.Product', 'p')
            ->leftJoin('ug.productVariantUploadGroups', 'pvug')
            ->leftJoin('pvug.ProductVariant', 'pv')
            ->leftJoin('pv.product', 'pvp')
            ->andWhere('(p.id = :productId OR pvp.id = :productId)')
            ->setParameter('productId', $productId)
            ->getQuery();

        if ($locale !== null) {
            $query->setHint(Query::HINT_CUSTOM_OUTPUT_WALKER, IndexedTranslationWalker::class);
            $query->setHint(TranslatableListener::HINT_TRANSLATABLE_LOCALE, $locale);
        }

        return $query->getResult();
    }

    /**
     * @param int[] $productIds
     * @return array<int, list<array{id: int, path: string}>> keyed by product id, sequence-ordered
     */
    public function findListingImagePathsForProducts(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $query = $this->createQueryBuilder('u')
            ->select('COALESCE(p.id, pvp.id) AS productId', 'u.id AS uploadId', 'u.path AS path')
            ->innerJoin('u.uploadGroup', 'ug')
            ->leftJoin('ug.productUploadGroups', 'pug')
            ->leftJoin('pug.Product', 'p')
            ->leftJoin('ug.productVariantUploadGroups', 'pvug')
            ->leftJoin('pvug.ProductVariant', 'pv')
            ->leftJoin('pv.product', 'pvp')
            ->andWhere('(p.id IN (:ids) OR pvp.id IN (:ids))')
            ->andWhere('ug.type = :type')
            ->setParameter('ids', $productIds)
            ->setParameter('type', UploadGroupTypeEnum::IMAGE)
            ->orderBy('u.sequence', 'ASC')
            ->addOrderBy('u.id', 'ASC')
            ->getQuery();

        $rows = $this->hintQuery($query)->getScalarResult();

        $result = [];
        foreach ($rows as $row) {
            $productId = (int)$row['productId'];
            $result[$productId][] = ['id' => (int)$row['uploadId'], 'path' => $row['path']];
        }

        return $result;
    }

    public function findFirstImageUploadForProduct(Product $product, UploadGroupTypeEnum $type): ?Upload
    {
        return $this->createQueryBuilder('u')
            ->innerJoin('u.uploadGroup', 'ug')
            ->innerJoin('ug.productUploadGroups', 'pug')
            ->innerJoin('pug.Product', 'p')
            ->andWhere('p = :product')
            ->andWhere('ug.type = :type')
            ->setParameter('product', $product)
            ->setParameter('type', $type)
            ->orderBy('u.sequence', 'ASC')
            ->addOrderBy('u.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findFirstImageUploadForProductVariants(Product $product, UploadGroupTypeEnum $type): ?Upload
    {
        return $this->createQueryBuilder('u')
            ->innerJoin('u.uploadGroup', 'ug')
            ->innerJoin('ug.productVariantUploadGroups', 'pvug')
            ->innerJoin('pvug.ProductVariant', 'pv')
            ->andWhere('pv.product = :product')
            ->andWhere('ug.type = :type')
            ->setParameter('product', $product)
            ->setParameter('type', $type)
            ->orderBy('u.sequence', 'ASC')
            ->addOrderBy('u.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findFirstImageUploadForVariant(ProductVariant $variant, UploadGroupTypeEnum $type): ?Upload
    {
        return $this->createQueryBuilder('u')
            ->innerJoin('u.uploadGroup', 'ug')
            ->innerJoin('ug.productVariantUploadGroups', 'pvug')
            ->andWhere('pvug.ProductVariant = :variant')
            ->andWhere('ug.type = :type')
            ->setParameter('variant', $variant)
            ->setParameter('type', $type)
            ->orderBy('u.sequence', 'ASC')
            ->addOrderBy('u.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}

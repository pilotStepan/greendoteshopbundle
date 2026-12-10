<?php

namespace Greendot\EshopBundle\Repository\Project;

use DateTime;
use Doctrine\ORM\NoResultException;
use Greendot\EshopBundle\Entity\Project\Category;
use Greendot\EshopBundle\Entity\Project\CategoryParameterGroup;
use Greendot\EshopBundle\Entity\Project\Parameter;
use Greendot\EshopBundle\Entity\Project\ParameterGroup;
use Greendot\EshopBundle\Entity\Project\ParameterGroupType;
use Greendot\EshopBundle\Entity\Project\Person;
use Greendot\EshopBundle\Entity\Project\Product;
use Greendot\EshopBundle\Entity\Project\ProductVariant;
use Greendot\EshopBundle\Repository\HintedRepositoryBase;
use Greendot\EshopBundle\Repository\Utils\SafeJoin;
use Greendot\EshopBundle\Service\CategoryInfoGetter;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * @method Parameter|null find($id, $lockMode = null, $lockVersion = null)
 * @method Parameter|null findOneBy(array $criteria, array $orderBy = null)
 * @method Parameter[]    findAll()
 * @method Parameter[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class ParameterRepository extends HintedRepositoryBase
{
    use SafeJoin;

    public function __construct(
        ManagerRegistry                  $registry,
        private CategoryInfoGetter       $categoryInfoGetter,
        private CategoryRepository       $categoryRepository,
        private ParameterGroupRepository $parameterGroupRepository,
        LocaleSwitcher                   $localeSwitcher
    )
    {
        parent::__construct($registry, Parameter::class, $localeSwitcher);
    }

    public function findAvailableParametersByColorOrSize($productId, $color = null, $size = null)
    {
        $qb = $this->createQueryBuilder('p')
            ->join('p.productVariant', 'pv')
            ->where('pv.product = :productId')
            ->setParameter('productId', $productId);

        if ($color) {
            $subQb = $this->createQueryBuilder('subP')
                ->select('DISTINCT pv.id')
                ->join('subP.productVariant', 'pv')
                ->where('subP.data = :color')
                ->andWhere('pv.product = :productId')
                ->setParameter('color', $color)
                ->setParameter('productId', $productId);

            $variantIds = $subQb->getQuery()->getScalarResult();
            $variantIds = array_column($variantIds, 'id');

            $qb->andWhere($qb->expr()->in('pv.id', ':variantIds'))
                ->andWhere('p.parameterGroup = :parameterGroupColor')
                ->setParameter('variantIds', $variantIds)
                ->setParameter('parameterGroupColor', 2);
        }

        if ($size) {
            $subQb = $this->createQueryBuilder('subP')
                ->select('DISTINCT pv.id')
                ->join('subP.productVariant', 'pv')
                ->where('subP.data = :size')
                ->andWhere('pv.product = :productId')
                ->setParameter('size', $size)
                ->setParameter('productId', $productId);

            $variantIds = $subQb->getQuery()->getScalarResult();
            $variantIds = array_column($variantIds, 'id');

            $qb->andWhere($qb->expr()->in('pv.id', ':variantIds'))
                ->andWhere('p.parameterGroup = :parameterGroupSize')
                ->setParameter('variantIds', $variantIds)
                ->setParameter('parameterGroupSize', 1);
        }

        $qb->groupBy('p.data');

        return $qb->getQuery()->getResult();
    }

    public function findProductParameterGroupsParametersQB(ProductVariant $productVariant, ?QueryBuilder $queryBuilder = null): QueryBuilder
    {
        if (!$queryBuilder){
            $queryBuilder = $this->createQueryBuilder('parameter');
        }
        $alias = $queryBuilder->getAllAliases()[0];
        $queryBuilder
            ->leftJoin("$alias.parameterGroup", 'parameterGroup')
            ->leftJoin('parameterGroup.productParameterGroups', 'productParameterGroup')

            ->leftJoin('parameterGroup.parameterGroupFormat', 'format') // Get the type (e.g., 'color')
            ->leftJoin('Greendot\EshopBundle\Entity\Project\Colour', 'color', 'WITH', "format.name = 'color' AND color.hex = $alias.data")

            ->andWhere('productParameterGroup.isVariant = 1')
            ->andWhere('productParameterGroup.product = :product')
            ->setParameter('product', $productVariant->getProduct()->getId())
            ->andWhere("$alias.productVariant = :productVariant")
            ->setParameter('productVariant', $productVariant->getId())
        ;

        return $queryBuilder;

    }

    public function getVariantParametersLabel(ProductVariant $productVariant, string $separator = ', '): string
    {
        $queryBuilder = $this->createQueryBuilder('parameter');
        $queryBuilder->select("CASE WHEN format.name = 'color' THEN color.name ELSE parameter.data END as data");
        $variantDataQB = $this->findProductParameterGroupsParametersQB($productVariant, $queryBuilder);
        $results = $variantDataQB->getQuery()->getResult();

        if (!$results) {
            return '';
        }

        return implode($separator, array_column($results, 'data'));
    }

    /**
     * Variant parameters as "Group: value unit" pairs, e.g. "Barva: Hnědá, Šířka: 24 mm".
     */
    public function getVariantParametersDetailedLabel(ProductVariant $productVariant, string $separator = ', '): string
    {
        $queryBuilder = $this->createQueryBuilder('parameter')
            ->select(
                "CASE WHEN format.name = 'color' THEN COALESCE(color.name, parameter.data) ELSE parameter.data END AS parameterValue",
                'parameterGroup.name AS groupName',
                'parameterGroup.unit AS unit',
            );

        // Scalar results bypass the Gedmo listener, so the walker translates group names and values in SQL.
        $results = $this->hintQuery(
            $this->findProductParameterGroupsParametersQB($productVariant, $queryBuilder)
                ->addOrderBy('parameter.sequence', 'ASC')
                ->addOrderBy('parameterGroup.id', 'ASC')
                ->getQuery()
        )->getResult();

        $groups = [];
        foreach ($results as $result) {
            $value = trim((string)$result['parameterValue']);
            if ($value === '') {
                continue;
            }
            if (!empty($result['unit'])) {
                $value .= "\u{00A0}" . $result['unit'];
            }

            $groupName = (string)$result['groupName'];
            $groups[$groupName][$value] = $value;
        }

        $parts = [];
        foreach ($groups as $groupName => $values) {
            $parts[] = $groupName !== ''
                ? sprintf('%s: %s', $groupName, implode(', ', $values))
                : implode(', ', $values);
        }

        return implode($separator, $parts);
    }

    public function add(Parameter $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(Parameter $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * One parameter per distinct value of $parameterGroup across the given variants; none without a group.
     *
     * @param list<int> $productVariantIds
     * @return list<Parameter>
     */
    public function getDistinctDataOfParameterGroupForProductVariantArray(?ParameterGroup $parameterGroup, array $productVariantIds): array
    {
        if ($parameterGroup === null || $productVariantIds === []) {
            return [];
        }

        return $this->createQueryBuilder('p')
            ->andWhere('p.parameterGroup = :group')->setParameter('group', $parameterGroup)
            ->andWhere('p.productVariant IN (:variants)')->setParameter('variants', $productVariantIds)
            ->groupBy('p.data')
            ->getQuery()->getResult();
    }

    public function findParametersQB(QueryBuilder $queryBuilder, int $parameterGroupId): QueryBuilder
    {
        $alias = $queryBuilder->getRootAliases()[0];

        return $queryBuilder
            ->andWhere($alias . '.parameterGroup = :parameterGroupId')
            ->setParameter('parameterGroupId', $parameterGroupId);
    }

    public function getFilterTree(int $categoryId): array
    {
        $categoryParameterGroups = $this->getEntityManager()->getRepository(CategoryParameterGroup::class)
            ->createQueryBuilder('cpg')
            ->select('cpg', 'pg')
            ->innerJoin('cpg.parameterGroup', 'pg')
            ->where('cpg.category = :categoryId')
            ->setParameter('categoryId', $categoryId)
            ->getQuery()
            ->getResult();

        $result = [];
        foreach ($categoryParameterGroups as $categoryParameterGroup) {
            $parameterGroup = $categoryParameterGroup->getParameterGroup();

            $parameters = $this->getEntityManager()->getRepository(Parameter::class)
                ->createQueryBuilder('p')
                ->select('p')
                ->where('p.parameterGroup = :parameterGroup')
                ->setParameter('parameterGroup', $parameterGroup)
                ->getQuery()
                ->getResult();

            $groupedParameters = [];
            foreach ($parameters as $parameter) {
                $data = $parameter->getData();
                if (!in_array($data, $groupedParameters)) {
                    $groupedParameters[] = $data;
                }
            }

            $result[$parameterGroup->getName()] = $groupedParameters;
        }

        return $result;
    }

    public function getByGroupAndMostSuperiorCategoryQB(ParameterGroup $parameterGroup, Category $category)
    {

        $allCategories = $this->categoryInfoGetter->getAllSubCategories($category);
        $categoryids = [];
        foreach ($allCategories as $category) {
            $categoryids[] = $category->getId();
        }

        return $this->createQueryBuilder('p')
            ->andWhere('p.parameterGroup = :parameterGroup')
            ->setParameter('parameterGroup', $parameterGroup)
            ->join('p.productVariant', 'pv')
            ->join('pv.product', 'pr')
            ->join('pr.categoryProducts', 'cp')
            ->andWhere('cp.category IN (:categoryIds)')
            ->setParameter('categoryIds', $categoryids)
            ->groupBy('p.data')
            ->getQuery()->getResult();
    }


    public function getProductParametersByTopCategory(QueryBuilder $queryBuilder, int $categoryId): QueryBuilder
    {
        $allCategoryIds = [
            $categoryId,
            ...$this->categoryRepository->findAllChildrenIds($categoryId)
        ];

        // dd($allCategoryIds);

        $alias = $queryBuilder->getRootAliases()[0];

        $this->safeJoin($queryBuilder, $alias, "productVariant", 'pv', 'inner');
        $this->safeJoin($queryBuilder, 'pv', 'product', 'pr', 'inner');
        $this->safeJoin($queryBuilder, 'pr', "categoryProducts", 'cp', 'inner');
        $this->safeJoin($queryBuilder, 'cp', "category", 'ca', 'inner');
        $this->safeJoin($queryBuilder, 'ca', "categorySubCategories", 'cc', 'left');
        $this->safeJoin($queryBuilder, $alias, 'parameterGroup', 'pg', 'inner');

        return $queryBuilder
            ->andWhere('ca.id IN (:categoryIds)')
            ->andWhere('pg.isFilter=1')
            ->setParameter('categoryIds', $allCategoryIds)
            ->groupBy($alias . '.data')
            ->addOrderBy($alias . '.sequence', "ASC");

    }

    public function getProductParametersByProducer(QueryBuilder $queryBuilder, int $producerId) : QueryBuilder
    {
        $alias = $queryBuilder->getRootAliases()[0];

        $this->safeJoin($queryBuilder, $alias, "productVariant", 'pv', 'inner');
        $this->safeJoin($queryBuilder, 'pv', 'product', 'pr', 'inner');
        $this->safeJoin($queryBuilder, 'pr', "producer", 'pc', 'inner');
        $this->safeJoin($queryBuilder, $alias, 'parameterGroup', 'pg', 'inner');

        return $queryBuilder
            ->orWhere('pc.id = :producerId')
            ->andWhere('pg.isFilter=1')
            ->setParameter('producerId', $producerId)
            ->groupBy($alias.'.data');

    }

    public function getProductParametersByDiscount(QueryBuilder $queryBuilder, DateTime $date = new \DateTime): QueryBuilder
    {
        $alias = $queryBuilder->getRootAliases()[0];

        $this->safeJoin($queryBuilder, $alias, "productVariant", 'pv', 'inner');
        $this->safeJoin($queryBuilder, 'pv', 'price', 'price', 'left');

        return $queryBuilder
            ->andWhere('price.validFrom <= :date')
            ->andWhere('price.validUntil >= :date OR price.validUntil IS NULL')
            ->andWhere('price.discount IS NOT NULL AND price.discount > 0')
            ->setParameter('date', $date)
            ->groupBy($alias.'.data');
    }


    public function getByManufacturerGroupAndMostSuperiorCategoryQB(QueryBuilder $queryBuilder, int $category){

        $category = $this->categoryRepository->find($category);
        $parameterGroup = $this->parameterGroupRepository->findOneBy(["name" => "Manufacturer"]);
        $alias = $queryBuilder->getRootAliases()[0];

        $allCategories = $this->categoryInfoGetter->getAllSubCategories($category);
        $categoryids = [];
        foreach ($allCategories as $category){
            $categoryids[] = $category->getId();
        }

        return $queryBuilder
            ->andWhere($alias.'.parameterGroup = :parameterGroup')
            ->setParameter('parameterGroup', $parameterGroup)
            ->join($alias.'.productVariant', 'pv')
            ->join('pv.product', 'pr')
            ->join('pr.categoryProducts', 'cp')
            ->andWhere('cp.category IN (:categoryIds)')
            ->setParameter('categoryIds', $categoryids)
            ->groupBy($alias.'.data');
    }

    public function getParameterByDataAndProductVariant(ParameterGroup|string $parameterGroup, ProductVariant $productVariant): Parameter|null
    {
        $qb = $this->createQueryBuilder("p")
            ->leftJoin("p.parameterGroup", "pg");
        $qb->andWhere("p.productVariant = :productVariant")->setParameter("productVariant", $productVariant);

        if (is_string($parameterGroup)) {
            $qb->andWhere("pg.name LIKE :parameterGroup")
                ->setParameter("parameterGroup", "%" . $parameterGroup . "%");
        } else {
            $qb->andWhere("pg.id = :parameterGroup")
                ->setParameter("parameterGroup", $parameterGroup->getId());
        }
        $qb->groupBy("p.data");
        return $qb->getQuery()->getOneOrNullResult();
    }


    public function findProductParameterGroups(Product $product, array|null $commonParameterGroups = null)
    {
        $qb = $this->createQueryBuilder('p')
            ->leftJoin('p.parameterGroup', 'pg')
            ->andWhere('pg.isProductParameter = 1')
            ->andWhere('p.productVariant in (:productVariants)')
            ->setParameter('productVariants', $product->getProductVariants());

            if ($commonParameterGroups != null){
                $qb->andWhere('p.parameterGroup not in (:pgarray)')->setParameter('pgarray', $commonParameterGroups)
                    ->groupBy("pg.id");
            }
            $qb->groupBy('p.parameterGroup');

            return $qb->getQuery()->getResult();
    }

    /*
     * Returns array of unique parameters
     */
    public function findCommonParameters(Product $product): array
    {
        $parameterGroups = $this->createQueryBuilder('p')
            ->leftJoin('p.parameterGroup', 'pg')
            ->andWhere('pg.isProductParameter = true')
            ->andWhere('p.productVariant in (:variants)')
            ->setParameter('variants', $product->getProductVariants())
            ->select('pg.id')
            ->distinct(true)
            ->getQuery()->getResult();

        $parameterGroups = array_column($parameterGroups, 'id');

        /*
         * Check if the parameter is same for all variants and add common parameters to return array
         */
        $returnArray = [];
        foreach ($parameterGroups as $groupId) {
            $groupedResult = $this->createQueryBuilder('p')
                ->leftJoin('p.parameterGroup', 'pg')
                ->andWhere('pg.isProductParameter = true')
                ->andWhere('p.productVariant in (:variants)')
                ->setParameter('variants', $product->getProductVariants())
                ->andWhere('p.parameterGroup = :groupid')
                ->setParameter('groupid', $groupId)
                ->groupBy('p.data')
                ->select('p')
                ->addSelect('COUNT(p.id)')
                ->getQuery()->getResult();

            if (count($groupedResult) == 1 and $groupedResult[0][1] >= $product->getProductVariants()->count()) {
                $returnArray[] = $groupedResult[0][0];
            }
        }
        return $returnArray;
    }

    public function getSingleParameterByParameterGroupForCategory(string $parameterGroupName, Category $category): Parameter|null
    {
        try {
            $qb = $this->createQueryBuilder("p")
                ->leftJoin("p.parameterGroup", "pg")
                ->andWhere("pg.name LIKE :parameterGroup")
                ->setParameter("parameterGroup", "%" . $parameterGroupName . "%")
                ->andWhere("p.category = :category")->setParameter("category", $category)
                ->getQuery()->getSingleResult();
        } catch (NoResultException $exception) {
            $qb = null;
        }
        return $qb;
    }


    public function getByCategoryAndGroupType(Category|int $category, ParameterGroupType|int $parameterGroupType): array
    {
        if ($category instanceof Category) {
            $category = $category->getId();
        }
        if ($parameterGroupType instanceof ParameterGroupType) {
            $parameterGroupType = $parameterGroupType->getId();
        }


        return $this->createQueryBuilder('parameter')
            ->leftJoin('parameter.parameterGroup', 'pg')
            ->andWhere('parameter.category = :category')
            ->setParameter('category', $category)
            ->andWhere('pg.type = :type')
            ->setParameter('type', $parameterGroupType)
            ->getQuery()->getResult();
    }

    public function getCategoryParameterByGroup(Category|int $category, ParameterGroup|int $parameterGroup): array
    {
        if ($category instanceof Category){
            $category = $category->getId();
        }
        if ($parameterGroup instanceof ParameterGroup){
            $parameterGroup = $parameterGroup->getId();
        }

        return $this->createQueryBuilder('parameter')
            ->andWhere('parameter.category = :category')
            ->setParameter('category', $category)
            ->andWhere('parameter.parameterGroup = :pg')
            ->setParameter('pg', $parameterGroup)
            ->getQuery()->getResult();
    }

    /**
     * @param Category|Product|ProductVariant|Person $entity
     * @param int|ParameterGroupType|null $parameterGroupType
     * @param array<'excludeIsVariant'|'unique', bool> $options
     * @return array
     */
    public function getFormattedParameters(Category|Product|ProductVariant|Person $entity, int|ParameterGroupType|null $parameterGroupType = null, array $options = []): array
    {
        if ($parameterGroupType instanceof ParameterGroupType) $parameterGroupType = $parameterGroupType->getId();

        $qb = $this->createQueryBuilder('parameter')
            ->select('parameter.data as data', 'parameter_group.name as parameter_group_name', 'parameter_group.unit as unit', 'parameter_group_filter_type.name as filter_type')
            ->leftJoin('parameter.parameterGroup', 'parameter_group')
            ->leftJoin('parameter_group.parameterGroupFilterType', 'parameter_group_filter_type')
        ;

        if (isset($options['unique']) && $options['unique']){
            $qb->distinct();
        }

        if ($parameterGroupType){
            $qb->andWhere('parameter_group.type = :parameter_group_type')
                ->setParameter('parameter_group_type', $parameterGroupType);
        }
        $productToExclude = null;
        switch (get_class($entity)){
            case Category::class:
                $qb->andWhere('parameter.category = :entity')
                    ->setParameter('entity', $entity);
                break;
            case Person::class:
                $qb->andWhere('parameter.person = :entity')
                    ->setParameter('entity', $entity);
                break;
            case ProductVariant::class:
                $productToExclude = $entity->getProduct();
                $qb->andWhere('parameter.productVariant = :entity')
                    ->setParameter('entity', $entity);
                break;
            case Product::class:
                $productToExclude = $entity;
                $qb->andWhere('parameter.productVariant in (:entity)')
                    ->setParameter('entity', $entity->getProductVariants());
                break;
        }

        if ($productToExclude && isset($options['excludeIsVariant']) && $options['excludeIsVariant']){
            $excludedParameterGroupIds = [];
            foreach ($productToExclude->getProductParameterGroups() as $parameterGroup){
                if (!$parameterGroup->isIsVariant()) continue;
                $excludedParameterGroupIds[] = $parameterGroup->getParameterGroup()->getId();
            }
            if (!empty($excludedParameterGroupIds)){
                $qb->andWhere('parameter_group.id NOT IN (:excludedParameterGroups)')
                    ->setParameter('excludedParameterGroups', $excludedParameterGroupIds);
            }
        }

        $data = $this->hintQuery($qb->getQuery())->getResult();

        $result = [];
        foreach ($data as $item){
            $group = $item['parameter_group_name'];

            if (!isset($result[$group])){
                $result[$group] = [
                    'unit' => $item['unit'],
                    'filter' => $item['filter_type'],
                    'values' => [],
                ];
            }
            $result[$group]['values'][] = $item['data'];
        }

        return $result;
    }

    public function getParametersForProductQB(Product|int $product): QueryBuilder
    {
        if ($product instanceof Product) $product = $product->getId();
        return $this->createQueryBuilder('parameter')
            ->leftJoin('parameter.productVariant', 'productVariant')
            ->andWhere('productVariant.product = :product')
            ->setParameter('product', $product);
    }

    
    public function calculateParametersForProductIds(array $productIds): array
    {
        if (empty($productIds)) {
            return [];
        }

        $results = $this->createQueryBuilder('parameter')
            ->leftJoin('parameter.productVariant', 'pv')
            ->leftJoin('parameter.parameterGroup', 'pg')
            ->select('parameter.data', 'pg.name', 'IDENTITY(pv.product) AS productId')
            ->where('pv.product IN (:ids)')
            ->setParameter('ids', $productIds)
            ->getQuery()
            ->getArrayResult();

        $map = [];

        foreach ($results as $row) {
            $pid = $row['productId'];
            
            if (!isset($map[$pid])) {
                $map[$pid] = [];
            }

            $map[$pid][] = [
                'name' => $row['name'],
                'data' => $row['data'],
            ];
        }

        return $map;
    }
}

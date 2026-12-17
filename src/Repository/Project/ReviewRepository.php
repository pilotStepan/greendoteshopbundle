<?php

namespace Greendot\EshopBundle\Repository\Project;

use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Greendot\EshopBundle\Entity\Project\Review;
use Greendot\EshopBundle\Entity\Project\Product;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Symfony\Contracts\Service\ResetInterface;

class ReviewRepository extends ServiceEntityRepository implements ResetInterface
{
    /** @var array<int, array{count: int, average: float}> product id => its approved reviews */
    private array $rememberedRatings = [];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Review::class);
    }

    public function findByProductQB(int $productId, QueryBuilder $queryBuilder): QueryBuilder
    {
        $alias = $queryBuilder->getRootAliases()[0];

        return $queryBuilder
            ->andWhere(sprintf('%s.Product = :productId', $alias))
            ->setParameter('productId', $productId)
        ;
    }

    /**
     * Compute review distribution and average on *any* filtered QB.
     *
     * @param QueryBuilder $queryBuilder filtered, unpaginated QB (root alias must be "r")
     * @return array{distribution: array<int,int>, avgRating: float}
     */
    public function getStats(QueryBuilder $queryBuilder): array
    {
        // Clone & reset (select, join, group, etc.) so we don’t pollute the original QB or inherit unwanted clauses
        $distQB = clone $queryBuilder;
        $distQB
            ->resetDQLPart('select')
            ->resetDQLPart('orderBy')
            ->resetDQLPart('join')
            ->select('r.stars AS stars', 'COUNT(DISTINCT r.id) AS total')
            ->andWhere('r.is_approved = true')
            ->groupBy('r.stars')
        ;

        $rows = $distQB->getQuery()->getScalarResult();

        $distribution = array_fill(1, 5, 0);
        foreach ($rows as $row) {
            $s = (int)$row['stars'];
            if ($s >= 1 && $s <= 5) {
                $distribution[$s] = (int)$row['total'];
            }
        }
        $distribution = array_reverse($distribution, true);

        // For the average, sum/count in PHP, so we can round consistently (and avoid any DB-specific AVG quirks)
        $avgQB = clone $queryBuilder;
        $avgQB
            ->resetDQLPart('select')
            ->resetDQLPart('orderBy')
            ->resetDQLPart('groupBy')
            ->resetDQLPart('having')
            ->resetDQLPart('join')
            ->select(
                'COUNT(DISTINCT r.id) AS cnt',
                'SUM(r.stars) AS sumStars',
            )
            ->andWhere('r.is_approved = true')
        ;

        $result = $avgQB->getQuery()->getScalarResult()[0];
        $count = (int)$result['cnt'];
        $sumStars = (float)$result['sumStars'];
        $avgRating = $count > 0
            ? round($sumStars / $count, 2)
            : 0.0;

        return [
            'distribution' => $distribution,
            'avgRating' => $avgRating,
        ];
    }
    
    /**
     * Counts the products' reviews at once, so that getReviewCountForProduct() and getAvgRatingValueForProduct() do not
     * query each of them. RememberedPricesListener forgets the result whenever reviews may have changed.
     *
     * @param int[] $productIds
     */
    public function rememberRatings(array $productIds): void
    {
        $missingIds = array_values(array_filter($productIds, fn (int $id) => !isset($this->rememberedRatings[$id])));
        if ($missingIds === []) {
            return;
        }

        $rows = $this->createQueryBuilder('r')
            ->select('IDENTITY(r.Product) AS productId', 'COUNT(r.id) AS total', 'SUM(r.stars) AS stars')
            ->andWhere('r.Product IN (:ids)')
            ->andWhere('r.is_approved = true')
            ->setParameter('ids', $missingIds)
            ->groupBy('r.Product')
            ->getQuery()
            ->getScalarResult();

        $this->rememberedRatings += array_fill_keys($missingIds, ['count' => 0, 'average' => 0.0]);
        foreach ($rows as $row) {
            $this->rememberedRatings[(int) $row['productId']] = [
                'count'   => (int) $row['total'],
                'average' => round((float) $row['stars'] / (int) $row['total'], 2),
            ];
        }
    }

    public function reset(): void
    {
        $this->rememberedRatings = [];
    }

    public function getAvgRatingValueForProduct(Product $product): float
    {
        if (isset($this->rememberedRatings[$product->getId()])) {
            return $this->rememberedRatings[$product->getId()]['average'];
        }

        $qb = $this->createQueryBuilder('r');
        $qb = $this->findByProductQB($product->getId(), $qb);
        $stats = $this->getStats($qb);
        
        return $stats['avgRating'];
    }
    
    public function getReviewCountForProduct(Product $product): int
    {
        if (isset($this->rememberedRatings[$product->getId()])) {
            return $this->rememberedRatings[$product->getId()]['count'];
        }

        return (int)$this->createQueryBuilder('r')
            ->select('COUNT(DISTINCT r.id)')
            ->andWhere('r.Product = :productId')
            ->andWhere('r.is_approved = true')
            ->setParameter('productId', $product->getId())
            ->getQuery()
            ->getSingleScalarResult();
    }
}

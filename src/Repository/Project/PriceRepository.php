<?php

namespace Greendot\EshopBundle\Repository\Project;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Greendot\EshopBundle\Entity\Project\Price;
use Greendot\EshopBundle\Entity\Project\Product;
use Greendot\EshopBundle\Entity\Project\ProductVariant;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\ORM\QueryBuilder;
use Greendot\EshopBundle\Entity\Project\Category;
use Greendot\EshopBundle\Entity\Project\Event;
use Greendot\EshopBundle\Enum\DiscountAmountType;
use Greendot\EshopBundle\Enum\DiscountCalculationType;
use Greendot\EshopBundle\Enum\VatCalculationType;
use Symfony\Contracts\Service\ResetInterface;


/**
 * @extends ServiceEntityRepository<Price>
 *
 * @method Price|null find($id, $lockMode = null, $lockVersion = null)
 * @method Price|null findOneBy(array $criteria, array $orderBy = null)
 * @method Price[]    findAll()
 * @method Price[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class PriceRepository extends ServiceEntityRepository implements ResetInterface
{
    /** @var array<string, array<int, list<Price>>> second => variant id => its prices valid at that second */
    private array $rememberedPrices = [];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Price::class);
    }

    public function save(Price $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(Price $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Loads the variants' prices at once, so that findPricesByDateAndProductVariantNew(), getMinimalAmount() and
     * getUniqueMinimalAmounts() do not query them again for the same second. RememberedPricesListener forgets them whenever prices may have changed.
     *
     * @param int[] $productVariantIds
     */
    public function rememberPrices(array $productVariantIds, \DateTimeInterface $date): void
    {
        $second = $date->format('Y-m-d H:i:s');
        $missingIds = array_values(array_filter(
            $productVariantIds,
            fn (int $id) => !isset($this->rememberedPrices[$second][$id]),
        ));
        if ($missingIds === []) {
            return;
        }

        // The purchase line is the inverse side of a one-to-one, so Doctrine would otherwise query it for every price
        $prices = $this->createQueryBuilder('p')
            ->addSelect('line')
            ->leftJoin('p.purchaseProductVariant', 'line')
            ->andWhere('p.productVariant IN (:ids)')
            ->setParameter('ids', $missingIds)
            ->andWhere('p.validFrom <= :date')
            ->andWhere('p.validUntil >= :date OR p.validUntil IS NULL')
            ->setParameter('date', $second)
            ->orderBy('p.minimalAmount', 'DESC')
            ->addOrderBy('p.price', 'ASC')
            ->addOrderBy('p.discount', 'DESC')
            ->getQuery()
            ->getResult();

        $this->rememberedPrices[$second] = array_fill_keys($missingIds, []) + ($this->rememberedPrices[$second] ?? []);
        foreach ($prices as $price) {
            $this->rememberedPrices[$second][$price->getProductVariant()->getId()][] = $price;
        }
    }

    public function reset(): void
    {
        $this->rememberedPrices = [];
    }

    /**
     * @return list<Price>|null null when rememberPrices() was not called for the variant and second
     */
    private function recallPrices(ProductVariant $productVariant, \DateTimeInterface $date): ?array
    {
        return $this->rememberedPrices[$date->format('Y-m-d H:i:s')][$productVariant->getId()] ?? null;
    }

    public function findCheapestPriceForProduct(Product $product): ?Price
    {
        return $this->createQueryBuilder('p')
            ->select('p, (p.price * (1 - COALESCE(p.discount, 0)) * (1 + COALESCE(p.vat, 0))) as HIDDEN calculatedPrice')
            ->join('p.productVariant', 'pv')
            ->where('pv.product = :product')
            ->andWhere('p.validFrom <= :now')
            ->andWhere('(p.validUntil IS NULL OR p.validUntil > :now)')
            ->setParameter('product', $product)
            ->setParameter('now', new \DateTime())
            ->orderBy('p.minimalAmount', 'ASC')
            ->addOrderBy('calculatedPrice', 'ASC') 
            // ->orderBy('calculatedPrice', 'ASC') 
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }


    /**
     * @param array<int|string> $productIds
     *
     * @return array<int, Price> product id => its cheapest price, for products that have one
     */
    public function findCheapestPricesForProducts(array $productIds): array
    {
        if (empty($productIds)) return [];

        $cheapest = $this->getEntityManager()->getConnection()->executeQuery(
            'SELECT ranked.id, ranked.product_id FROM (
                SELECT p.id, pv.product_id,
                    ROW_NUMBER() OVER (
                        PARTITION BY pv.product_id
                        ORDER BY p.minimal_amount ASC, (p.price * (1 - COALESCE(p.discount, 0)) * (1 + COALESCE(p.vat, 0))) ASC
                    ) AS price_rank
                FROM price p
                JOIN product_variant pv ON p.product_variant_id = pv.id
                WHERE pv.product_id IN (:productIds)
                  AND pv.is_active = 1
                  AND p.valid_from <= :now
                  AND (p.valid_until IS NULL OR p.valid_until > :now)
            ) ranked
            WHERE ranked.price_rank = 1',
            ['productIds' => array_values($productIds), 'now' => (new \DateTime())->format('Y-m-d H:i:s')],
            ['productIds' => ArrayParameterType::INTEGER],
        )->fetchAllKeyValue();
        if ($cheapest === []) {
            return [];
        }

        // The purchase line is the inverse side of a one-to-one, so Doctrine would otherwise query it for every price
        $prices = $this->createQueryBuilder('p')
            ->addSelect('line')
            ->leftJoin('p.purchaseProductVariant', 'line')
            ->andWhere('p.id IN (:ids)')
            ->setParameter('ids', array_keys($cheapest))
            ->getQuery()
            ->getResult();

        $pricesByProduct = [];
        foreach ($prices as $price) {
            $pricesByProduct[(int) $cheapest[$price->getId()]] = $price;
        }

        return $pricesByProduct;
    }

    public function findPricesByDateAndProductVariant(ProductVariant $productVariant, \DateTime $date, ?int $minimalAmount = 1, int|null $vat = null): array
    {
        $qb = $this->createQueryBuilder('p');
        $qb
            ->andWhere('p.productVariant = :productVariant')
            ->setParameter('productVariant', $productVariant)
            ->andWhere('p.validFrom <= :date')
            ->setParameter('date', $date)
            ->andWhere(
                $qb->expr()->orX(
                    'p.validUntil >= :date',
                    'p.validUntil IS NULL'
                )
            )
            ->orderBy('p.minimalAmount', 'DESC')
            ->addOrderBy('p.price', 'ASC')
            ->groupBy('p.minimalAmount');
        if ($minimalAmount and $minimalAmount > 0){
            $qb->andWhere('p.minimalAmount <= :minAmount')
            ->setParameter('minAmount', $minimalAmount);
        }
        if ($vat) {
            $qb->andWhere('p.vat = :vat')
                ->setParameter('vat', $vat);
        }
        return $qb->getQuery()->getResult();
    }

    public function findPricesByDateAndProductVariantNew(ProductVariant $productVariant, \DateTime $date, ?int $minimalAmount = 1, int|null $vat = null): array
    {
        $remembered = $this->recallPrices($productVariant, $date);
        if ($remembered !== null) {
            return $this->groupByMinimalAmount(array_filter(
                $remembered,
                static fn (Price $price) => (!$minimalAmount || $minimalAmount < 0 || $price->getMinimalAmount() <= $minimalAmount)
                    && (!$vat || $price->getVat() === $vat),
            ));
        }

        $qb = $this->createQueryBuilder('p');
        $qb
            ->andWhere('p.productVariant = :productVariant')
            ->setParameter('productVariant', $productVariant)
            ->andWhere('p.validFrom <= :date')
            ->setParameter('date', $date)
            ->andWhere(
                $qb->expr()->orX(
                    'p.validUntil >= :date',
                    'p.validUntil IS NULL'
                )
            )
            //->having($qb->expr()->max('p.discount'))
            ->orderBy('p.minimalAmount', 'DESC')
            ->addOrderBy('p.price', 'ASC')
            ->addOrderBy('p.discount', 'DESC')
        ;//->groupBy('p.minimalAmount');

        if ($minimalAmount and $minimalAmount > 0){
            $qb->andWhere('p.minimalAmount <= :minAmount')
                ->setParameter('minAmount', $minimalAmount);
        }
        if ($vat) {
            $qb->andWhere('p.vat = :vat')
                ->setParameter('vat', $vat);
        }

        return $this->groupByMinimalAmount($qb->getQuery()->getResult());
    }

    /**
     * @param iterable<Price> $prices
     *
     * @return array<int, array{price?: Price, discounted?: Price}> the first regular and discounted price per amount
     */
    private function groupByMinimalAmount(iterable $prices): array
    {
        $result = [];

        // Iterate through the original array and save only entities with unique minimalAmount
        foreach ($prices as $price) {
            assert($price instanceof Price);
            $isDiscounted = false;
            if ($price->getDiscount() > 0){
                $isDiscounted = true;
            }

            $uniqueMinimalAmount = $price->getMinimalAmount();

            $setPrice = $result[$uniqueMinimalAmount] ?? null;



            if (!$setPrice){ //if price for given minimal amount is not set
                if ($isDiscounted){
                    $result[$uniqueMinimalAmount]['discounted'] = $price;
                }else{
                    $result[$uniqueMinimalAmount]['price'] = $price;
                }
            } else{ //if price for given minimal amount is set
                if (!isset($setPrice['discounted']) and $isDiscounted){
                    $result[$uniqueMinimalAmount]['discounted'] = $price;
                }
                if (!isset($setPrice['price']) and !$isDiscounted){
                    $result[$uniqueMinimalAmount]['price'] = $price;
                }
            }

        }

        return $result;
    }

    public function findPriceByDateAndEvent(Event $event, \DateTime $date): array
    {
        $qb = $this->createQueryBuilder('p');
        $qb
            ->andWhere('p.event = :event')
            ->setParameter('event', $event)
            ->andWhere('p.validFrom <= :date')
            ->setParameter('date', $date)
            ->andWhere(
                $qb->expr()->orX(
                    'p.validUntil >= :date',
                    'p.validUntil IS NULL'
                )
            )
            ->addOrderBy('p.price', 'ASC')
            ->addOrderBy('p.discount', 'DESC');

        $prices = $qb->getQuery()->getResult();
        $result = [];

        foreach ($prices as $price) {
            assert($price instanceof Price);
            $isDiscounted = $price->getDiscount() > 0;

            if ($isDiscounted and !isset($result['discounted'])) {
                $result['discounted'] = $price;
            }
            if (!$isDiscounted and !isset($result['price'])) {
                $result['price'] = $price;
            }
        }

        return $result;
    }

    public function getMinimalAmount(ProductVariant $productVariant, \DateTime $date = new \DateTime("now")): int
    {
        $remembered = $this->recallPrices($productVariant, $date);
        if ($remembered !== null) {
            $amounts = array_map(static fn (Price $price) => $price->getMinimalAmount(), $remembered);

            return $amounts === [] ? 0 : (int) min($amounts);
        }

        $qb = $this->createQueryBuilder('p');
        $qb
            ->andWhere('p.productVariant = :productVariant')
            ->setParameter('productVariant', $productVariant)
            ->andWhere('p.validFrom <= :date')
            ->setParameter('date', $date)
            ->andWhere(
                $qb->expr()->orX(
                    'p.validUntil >= :date',
                    'p.validUntil IS NULL'
                )
            )
            ->orderBy('p.minimalAmount', 'ASC')
            ->setMaxResults(1);
        try {
            $qb = $qb->getQuery()->getSingleResult();
            if ($qb instanceof Price) {
                return $qb->getMinimalAmount();
            }
            return 0;
        } catch (NonUniqueResultException|NoResultException $exception) {
            return 0;
        }
    }

    public function getUniqueMinimalAmounts(ProductVariant $productVariant, \DateTime $date = new \DateTime("now")): array
    {
        $remembered = $this->recallPrices($productVariant, $date);
        if ($remembered !== null) {
            $amounts = array_unique(array_map(static fn (Price $price) => (int) $price->getMinimalAmount(), $remembered));
            sort($amounts);

            return $amounts;
        }

        $qb = $this->createQueryBuilder('p');
        $uniqueMinimalAmounts = $qb
            ->select('DISTINCT p.minimalAmount')
            ->andWhere('p.productVariant = :variant')
            ->andWhere('p.validFrom <= :date')
            ->andWhere($qb->expr()->orX('p.validUntil IS NULL', 'p.validUntil >= :date'))
            ->setParameter('variant', $productVariant)
            ->setParameter('date', $date)
            ->orderBy('p.minimalAmount', 'ASC')
            ->getQuery()
            ->getSingleColumnResult();
        return array_map('intval', $uniqueMinimalAmounts);
    }


    public function getPriceMinMaxQB(VatCalculationType $vatType, DiscountCalculationType $discountType) : QueryBuilder
    {
        
        $priceCalculation = $this->resolvePriceCalculationExpression($vatType, $discountType);
        return $this->createQueryBuilder('price')
            ->leftJoin('price.productVariant', 'pv')
            ->leftJoin('pv.product', 'p')
            ->select("MIN({$priceCalculation}) as priceMin, MAX({$priceCalculation}) as priceMax")
            ->andWhere('price.validFrom <= :date')
            ->andWhere('price.validUntil >= :date OR price.validUntil IS NULL')
            ->andWhere("price.minimalAmount = 1")
            ->setParameter('date', new \DateTime());
    }

    public function getPriceMinMaxForCategory(VatCalculationType $vatType, DiscountCalculationType $discountType, int $categoryId, $crawlUp = true) : array
    {
        
        $categoryIds = [$categoryId];
        if($crawlUp){
            $categoryRepository = $this->getEntityManager()->getRepository(Category::class);
            $categoryIds = $categoryRepository->findAllChildCategoryIds($categoryId);
        }

        return $this->getPriceMinMaxQB($vatType, $discountType)
            ->leftJoin('p.categoryProducts', 'cp')
            ->andWhere('cp.category IN(:categoryIds)')
            ->setParameter('categoryIds', $categoryIds)
            ->getQuery()
            ->getResult()[0];
    }

    public function getPriceMinMaxForProducer(VatCalculationType $vatType, DiscountCalculationType $discountType, int $producerId) : array
    {
        return $this->getPriceMinMaxQB($vatType, $discountType)
            ->innerJoin("p.producer", 'pc')
            ->orWhere('pc.id = :producerId')
            ->setParameter('producerId', $producerId)
            ->getQuery()
            ->getResult()[0];

    }

    public function getPriceMinMaxForDiscount(VatCalculationType $vatType, DiscountCalculationType $discountType) : array
    {
        return $this->getPriceMinMaxQB($vatType, $discountType)
            ->andWhere('price.discount IS NOT NULL AND price.discount > 0')
            ->getQuery()
            ->getResult()[0];
    }

    public function resolvePriceCalculationExpression(
        VatCalculationType $vatCalculationType,
        DiscountCalculationType $discountCalculationType
    ) {

        $priceCalculation = 'price.price';

        if($vatCalculationType === VatCalculationType::WithVAT) {
            $priceCalculation .= ' * (1 + COALESCE(price.vat, 0) / 100)';
        }
        elseif($vatCalculationType === VatCalculationType::WithoutVAT) {
            $priceCalculation .= '';
        }   
        elseif($vatCalculationType === VatCalculationType::OnlyVAT) {
            $priceCalculation .= ' * (COALESCE(price.vat, 0) / 100)';
        }
        
        if ($discountCalculationType === DiscountCalculationType::WithDiscount) {
            $priceCalculation .= ' * (1 - COALESCE(price.discount, 0) / 100 )';
        }
        elseif ($discountCalculationType === DiscountCalculationType::WithoutDiscount) {
            $priceCalculation .= '';

        }
        
        return $priceCalculation;
    }
}

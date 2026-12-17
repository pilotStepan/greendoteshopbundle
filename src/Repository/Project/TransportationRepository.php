<?php

namespace Greendot\EshopBundle\Repository\Project;

use Doctrine\Persistence\ManagerRegistry;
use Greendot\EshopBundle\Entity\Project\Transportation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;

/**
 * @method Transportation|null find($id, $lockMode = null, $lockVersion = null)
 * @method Transportation|null findOneBy(array $criteria, array $orderBy = null)
 * @method Transportation[]    findAll()
 * @method Transportation[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class TransportationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Transportation::class);
    }

    public function findOneByLowFree(?string $country = null): ?Transportation
    {
        $now = new \DateTimeImmutable();

        $qb = $this->createQueryBuilder('t');
        $qb->select('t')
            ->innerJoin('t.handlingPrices', 'h')
            ->andWhere('h.price > 0')
            ->andWhere('h.free_from_price >= 0')
            ->andWhere('h.validFrom <= :now')
            ->andWhere(
                $qb->expr()->orX(
                    'h.validUntil >= :now',
                    'h.validUntil IS NULL',
                ),
            )
            ->setParameter('now', $now)
            ->orderBy('h.free_from_price', 'ASC')
            ->addOrderBy('h.price', 'ASC')
            ->setMaxResults(1)
        ;

        if ($country !== null) {
            $qb->andWhere('t.country = :country')
                ->setParameter('country', $country)
            ;
        }

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Without loading the payment types, because PaymentTypeEventListener prices the cart for each one.
     *
     * @param list<int> $transportationIds
     *
     * @return array<int, list<int>> transportation id => payment type ids; only transportations that have some
     */
    public function findPaymentTypeIds(array $transportationIds): array
    {
        if ($transportationIds === []) {
            return [];
        }

        $rows = $this->createQueryBuilder('t')
            ->select('t.id AS transportationId', 'p.id AS paymentTypeId')
            ->innerJoin('t.paymentTypes', 'p')
            ->andWhere('t.id IN (:ids)')
            ->setParameter('ids', $transportationIds)
            ->orderBy('p.id', 'ASC')
            ->getQuery()
            ->getScalarResult();

        $paymentTypeIds = [];
        foreach ($rows as $row) {
            $paymentTypeIds[(int) $row['transportationId']][] = (int) $row['paymentTypeId'];
        }

        return $paymentTypeIds;
    }
}

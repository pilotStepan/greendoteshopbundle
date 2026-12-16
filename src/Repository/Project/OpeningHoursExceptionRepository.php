<?php

namespace Greendot\EshopBundle\Repository\Project;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Greendot\EshopBundle\Entity\Project\OpeningHoursException;

/**
 * @extends ServiceEntityRepository<OpeningHoursException>
 */
class OpeningHoursExceptionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OpeningHoursException::class);
    }

    /**
     * @return list<OpeningHoursException> with intervals loaded
     */
    public function findForCategory(int $categoryId): array
    {
        return $this->createQueryBuilder('exception')
            ->leftJoin('exception.intervals', 'openingInterval')->addSelect('openingInterval')
            ->andWhere(':category MEMBER OF exception.categories')
            ->setParameter('category', $categoryId)
            ->orderBy('exception.id')
            ->getQuery()
            ->getResult();
    }
}

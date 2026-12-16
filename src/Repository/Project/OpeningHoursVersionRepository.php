<?php

namespace Greendot\EshopBundle\Repository\Project;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Greendot\EshopBundle\Entity\Project\OpeningHoursVersion;

/**
 * @extends ServiceEntityRepository<OpeningHoursVersion>
 */
class OpeningHoursVersionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OpeningHoursVersion::class);
    }

    /**
     * @return list<OpeningHoursVersion> with intervals loaded
     */
    public function findForCategory(int $categoryId): array
    {
        return $this->createQueryBuilder('version')
            ->leftJoin('version.intervals', 'openingInterval')->addSelect('openingInterval')
            ->andWhere('version.category = :category')
            ->setParameter('category', $categoryId)
            ->orderBy('version.validFrom')
            ->getQuery()
            ->getResult();
    }
}

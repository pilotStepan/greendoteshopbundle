<?php

namespace Greendot\EshopBundle\Repository\Project;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Greendot\EshopBundle\Entity\Project\ConversionRate;
use Greendot\EshopBundle\Entity\Project\Currency;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @extends ServiceEntityRepository<ConversionRate>
 *
 * @method ConversionRate|null find($id, $lockMode = null, $lockVersion = null)
 * @method ConversionRate|null findOneBy(array $criteria, array $orderBy = null)
 * @method ConversionRate[]    findAll()
 * @method ConversionRate[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class ConversionRateRepository extends ServiceEntityRepository implements ResetInterface
{
    /** @var array<string, ?ConversionRate> currency id and second => rate */
    private array $ratesByDate = [];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ConversionRate::class);
    }

    public function save(ConversionRate $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);
        $this->reset();

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(ConversionRate $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);
        $this->reset();

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Every price asks for the rate, hundreds of times per page, so each answer is remembered. The date is part of
     * the key in whole seconds, which is how the database compares it, so a remembered rate is always the current one.
     */
    public function getByDate(int|Currency $currency, \DateTime $date = new \DateTime("now")): ?ConversionRate
    {
        if ($currency instanceof Currency) $currency = $currency->getId();

        $key = $currency . '|' . $date->format('Y-m-d H:i:s');
        if (array_key_exists($key, $this->ratesByDate)) {
            $rate = $this->ratesByDate[$key];
            // Long exports clear the entity manager, and a detached rate must not get back into it
            if ($rate === null || $this->getEntityManager()->contains($rate)) {
                return $rate;
            }
        }

        return $this->ratesByDate[$key] = $this->createQueryBuilder('conversion_rate')
            ->andWhere('conversion_rate.currency = :currency')
            ->setParameter('currency', $currency)
            ->andWhere('conversion_rate.validFrom <= :date')
            ->setParameter('date', $date)
            ->orderBy('conversion_rate.validFrom', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function reset(): void
    {
        $this->ratesByDate = [];
    }
}

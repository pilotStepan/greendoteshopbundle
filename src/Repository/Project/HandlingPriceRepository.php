<?php

namespace Greendot\EshopBundle\Repository\Project;

use Doctrine\ORM\EntityManagerInterface;
use Greendot\EshopBundle\Entity\Project\AdditionalPurchaseCost;
use Greendot\EshopBundle\Entity\Project\HandlingPrice;
use Greendot\EshopBundle\Entity\Project\PaymentType;
use Greendot\EshopBundle\Entity\Project\Transportation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @extends ServiceEntityRepository<HandlingPrice>
 */
class HandlingPriceRepository extends ServiceEntityRepository implements ResetInterface
{
    /** @var array<string, ?HandlingPrice> service, its id and second => price */
    private array $rememberedPrices = [];

    public function __construct(
        ManagerRegistry $registry,
        private readonly EntityManagerInterface $entityManager
    )
    {
        parent::__construct($registry, HandlingPrice::class);
    }

    /**
     * The service's price valid at the date, by default now.
     *
     * Pricing a carrier or payment asks several times, so the answer is remembered for the same second, which is how
     * the database compares the dates. RememberedPricesListener forgets it whenever prices may have changed.
     */
    public function GetByDate(Transportation|PaymentType|AdditionalPurchaseCost $entity, ?\DateTimeInterface $dateTime = null) : ?HandlingPrice
    {
        // If date is null, make it today
        if ($dateTime === null) {
            $dateTime = new \DateTime();
        }
        $type = match ($this->entityManager->getMetadataFactory()->getMetadataFor(get_class($entity))->getName()){
            AdditionalPurchaseCost::class => 'additionalPurchaseCost',
            Transportation::class => 'transportation',
            PaymentType::class => 'paymentType',
            default => throw new \LogicException(sprintf('No handling prices for %s.', get_class($entity))),
        };

        $key = $type . '|' . $entity->getId() . '|' . $dateTime->format('Y-m-d H:i:s');
        if (array_key_exists($key, $this->rememberedPrices)) {
            return $this->rememberedPrices[$key];
        }

        // Start building the query
        $qb = $this->createQueryBuilder('h');

        // Bind transportation/paymentType id
        $result = $qb
            ->andWhere('h.' . $type . ' = :val')
            ->setParameter('val', $entity->getId())
            // Bind date
            ->andWhere('h.validFrom <= :dateTime')
            ->andWhere(
                $qb->expr()->orX( // if validUntil IS NULL, it's the current HandlingPrice
                    'h.validUntil >= :dateTime',
                    'h.validUntil IS NULL'
                )
            )
            ->setParameter('dateTime', $dateTime->format('Y-m-d H:i:s'))
            // Get result
            ->getQuery()
            ->getResult();

        return $this->rememberedPrices[$key] = $result[0] ?? null;
    }

    public function reset(): void
    {
        $this->rememberedPrices = [];
    }

}

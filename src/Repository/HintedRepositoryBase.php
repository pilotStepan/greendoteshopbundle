<?php

namespace Greendot\EshopBundle\Repository;

use Gedmo\Translatable\Entity\Translation as GedmoTranslation;
use Gedmo\Translatable\TranslatableListener;
use Greendot\EshopBundle\Doctrine\IndexedTranslationWalker;
use Greendot\EshopBundle\Service\TranslationBatch;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Translation\LocaleSwitcher;

abstract class HintedRepositoryBase extends ServiceEntityRepository
{
    private LocaleSwitcher $localeSwitcher;

    public function __construct(ManagerRegistry $registry, $entityClass, LocaleSwitcher $localeSwitcher)
    {
        parent::__construct($registry, $entityClass);
        $this->localeSwitcher = $localeSwitcher;
    }

    final public function findHinted(int $id): ?object
    {
        $qb = $this->createQueryBuilder('e')
            ->andWhere('e.id = :id')
            ->setParameter('id', $id);
        $qb = $this->hintQuery($qb->getQuery());
        return $qb->getOneOrNullResult();

    }

    final public function findOneByHinted(array $criteria, ?array $orderBy = null): ?object
    {
        $stringCriteria = array_filter($criteria, static fn($v) => is_string($v) && $v !== '');

        if (count($stringCriteria) === 1) {
            $locale = $this->localeSwitcher->getLocale();

            if ($locale) {
                $field = array_key_first($stringCriteria);
                $value = $stringCriteria[$field];

                $entityId = $this->findIdInTranslations($locale, $field, $value);
                if ($entityId !== null) {
                    $entity = $this->findHinted($entityId);
                    if ($entity !== null) {
                        return $entity;
                    }
                }

                $entity = $this->findOneBy($criteria, $orderBy);
                if ($entity !== null) {
                    return $this->findHinted($entity->getId());
                }

                return null;
            }
        }

        $qb = $this->createQueryBuilder('e');
        $qb = $this->handleCriteria($qb, $criteria);
        $qb = $this->handleOrderBy($qb, $orderBy);
        return $this->hintQuery($qb->getQuery())->getOneOrNullResult();
    }

    private function findIdInTranslations(string $locale, string $field, string $value): ?int
    {
        $result = $this->getEntityManager()
            ->createQueryBuilder()
            ->select('t.foreignKey')
            ->from(GedmoTranslation::class, 't')
            ->where('t.locale = :locale')
            ->andWhere('t.objectClass = :class')
            ->andWhere('t.field = :field')
            ->andWhere('t.content = :value')
            ->setParameter('locale', $locale)
            ->setParameter('class', $this->getEntityName())
            ->setParameter('field', $field)
            ->setParameter('value', $value)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $result ? (int) $result['foreignKey'] : null;
    }

    final public function findByHinted(array $criteria, ?array $orderBy = null, $limit = null, $offset = null): array
    {
        $qb = $this->createQueryBuilder('e');

        $qb = $this->handleCriteria($qb, $criteria);
        $qb = $this->handleOrderBy($qb, $orderBy);

        if ($limit) $qb->setMaxResults($limit);

        if ($offset) $qb->setFirstResult($offset);

        return $this->getTranslatedResult($qb->getQuery());
    }

    final public function findAllHinted(): array
    {
        return $this->getTranslatedResult($this->createQueryBuilder('e')->getQuery());
    }

    public function findPropertyInLocale(object $entity,string $property, string $targetLocale): ?string
    {
        // Not Gedmo's findTranslations(): it compares foreign_key, a VARCHAR, to a number, which reads the whole table
        $translations = $this->getEntityManager()
            ->createQueryBuilder()
            ->select('t.content')
            ->from(GedmoTranslation::class, 't')
            ->where('t.foreignKey = :id')
            ->andWhere('t.locale = :locale')
            ->andWhere('t.objectClass = :class')
            ->andWhere('t.field = :field')
            ->andWhere('t.content IS NOT NULL')
            ->setParameter('id', (string) $entity->getId(), ParameterType::STRING)
            ->setParameter('locale', $targetLocale)
            ->setParameter('class', $this->getEntityName())
            ->setParameter('field', $property)
            ->getQuery()
            ->getSingleColumnResult();

        if ($translations !== []) {
            return $translations[0];
        }

        return $this->createQueryBuilder('e')
            ->select("e.$property")
            ->where('e.id = :id')
            ->setParameter('id', $entity->getId())
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function handleCriteria(QueryBuilder $qb, array $criteria): QueryBuilder
    {
        foreach ($criteria as $key => $value) {
            $paramName = 'val_' . preg_replace('/[^a-zA-Z0-9_]/', '', $key);
            $qb->andWhere(sprintf('e.%s = :%s', $key, $paramName));
            $qb->setParameter($paramName, $value);
        }
        return $qb;
    }

    private function handleOrderBy(QueryBuilder $qb, ?array $orderArray): QueryBuilder
    {
        if (!$orderArray) return $qb;

        foreach ($orderArray as $key => $value){
            $qb->addOrderBy('e.' . $key, $value);
        }
        return $qb;
    }


    /**
     * Loads entities with their translations. With hintQuery() alone, TranslatableListener still queries the
     * translations of each loaded entity again: always since ORM 3.8, before that when the parsed query is cached.
     *
     * @return array<mixed>
     */
    final protected function getTranslatedResult(Query $query): array
    {
        return (new TranslationBatch($this->getEntityManager()))->load(fn () => $this->hintQuery($query)->getResult());
    }

    /**
     * Joins the translations in SQL, so that the query can also filter and sort by them and select them as scalars.
     * To load a list of entities, use getTranslatedResult().
     */
    final public function hintQuery(Query $query): Query
    {
        $query->setHint(Query::HINT_CUSTOM_OUTPUT_WALKER, IndexedTranslationWalker::class);
        $query->setHint(TranslatableListener::HINT_TRANSLATABLE_LOCALE, $this->localeSwitcher->getLocale());

        return $query;
    }
}

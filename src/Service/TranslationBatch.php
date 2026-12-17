<?php

namespace Greendot\EshopBundle\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Gedmo\Translatable\TranslatableListener;

/**
 * TranslatableListener queries the translations of every entity it sees loaded. This loads those of all entities
 * loaded inside a callback, also by other listeners, with one query per entity class.
 *
 * Joining them with IndexedTranslationWalker is not enough: since ORM 3.8 the postLoad events fire after Gedmo's
 * hydrator has switched the listener back on, so it queries every entity anyway.
 */
final readonly class TranslationBatch
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    /**
     * @template T
     *
     * @param callable(): T $load
     *
     * @return T
     */
    public function load(callable $load): mixed
    {
        $listener = $this->findListener();
        // Without the fallback a missing translation empties the field; that stays up to the listener
        if ($listener === null || $listener->isSkipOnLoad() || !$listener->getTranslationFallback() || !$this->translates($listener)) {
            return $load();
        }

        $before = $this->translatableEntities($listener);
        $listener->setSkipOnLoad(true);
        try {
            return $load();
        } finally {
            $listener->setSkipOnLoad(false);
            // Also after a failure: what was loaded must not stay untranslated
            $this->translate($listener, array_diff_key($this->translatableEntities($listener), $before));
        }
    }

    private function findListener(): ?TranslatableListener
    {
        foreach ($this->entityManager->getEventManager()->getListeners(Events::postLoad) as $listener) {
            if ($listener instanceof TranslatableListener) {
                return $listener;
            }
        }

        return null;
    }

    private function translates(TranslatableListener $listener): bool
    {
        return $listener->getListenerLocale() !== $listener->getDefaultLocale()
            || $listener->getPersistDefaultLocaleTranslation();
    }

    /**
     * @return array<int, object> object id => loaded entity with translatable fields
     */
    private function translatableEntities(TranslatableListener $listener): array
    {
        $entities = [];
        foreach ($this->entityManager->getUnitOfWork()->getIdentityMap() as $class => $managed) {
            if (empty($listener->getConfiguration($this->entityManager, $class)['fields'])) {
                continue;
            }
            foreach ($managed as $entity) {
                if (!$this->entityManager->isUninitializedObject($entity)) {
                    $entities[spl_object_id($entity)] = $entity;
                }
            }
        }

        return $entities;
    }

    /**
     * Same result as TranslatableListener::postLoad(); a field without a translation keeps the entity's own value.
     *
     * @param array<int, object> $entities
     */
    private function translate(TranslatableListener $listener, array $entities): void
    {
        $byClass = [];
        foreach ($entities as $entity) {
            $metadata = $this->entityManager->getClassMetadata($entity::class);
            $byClass[$metadata->getName()][$metadata->getIdentifierValues($entity)['id']] = $entity;
        }

        $connection = $this->entityManager->getConnection();
        $unitOfWork = $this->entityManager->getUnitOfWork();
        foreach ($byClass as $class => $entitiesById) {
            $metadata = $this->entityManager->getClassMetadata($class);
            $config = $listener->getConfiguration($this->entityManager, $class);

            // Ids as strings: foreign_key is a VARCHAR and comparing it to numbers would not use the index
            $rows = $connection->fetchAllAssociative(
                'SELECT foreign_key, field, content FROM ext_translations
                 WHERE object_class = ? AND locale = ? AND content IS NOT NULL AND foreign_key IN (?)',
                [$config['useObjectClass'], $listener->getListenerLocale(), array_map(strval(...), array_keys($entitiesById))],
                [2 => ArrayParameterType::STRING],
            );

            foreach ($rows as ['foreign_key' => $id, 'field' => $field, 'content' => $content]) {
                if (!in_array($field, $config['fields'], true)) {
                    continue;
                }
                $entity = $entitiesById[(int) $id];
                $metadata->setFieldValue($entity, $field, $connection->convertToPHPValue($content, (string) $metadata->getTypeOfField($field)));
                // Otherwise a later flush would save the translation as the entity's own value
                $unitOfWork->setOriginalEntityProperty(spl_object_id($entity), $field, $metadata->getFieldValue($entity, $field));
            }
        }
    }
}

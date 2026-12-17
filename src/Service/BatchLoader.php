<?php

namespace Greendot\EshopBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\PersistentCollection;
use Greendot\EshopBundle\Entity\Project\Parameter;
use Greendot\EshopBundle\Entity\Project\Product;
use Greendot\EshopBundle\Entity\Project\ProductVariant;
use Greendot\EshopBundle\EventSubscriber\ParameterEventListener;
use Greendot\EshopBundle\EventSubscriber\ProductEventListener;
use Greendot\EshopBundle\Repository\Project\AvailabilityRepository;
use Greendot\EshopBundle\Repository\Project\ParameterRepository;

/**
 * Loads lazy relations of many entities at once, including their translations and the values that postLoad listeners
 * set. The entities end up the same as when Doctrine loads them one by one.
 *
 * To-one relations are loaded by id and never joined: a Doctrine filter (e.g. ProductActiveFilter) applies to joins
 * too, and would turn a hidden entity into a missing one.
 */
final readonly class BatchLoader
{
    public function __construct(
        private EntityManagerInterface      $entityManager,
        private ListenerManager             $listenerManager,
        private CurrencyManager             $currencyManager,
        private AvailabilityRepository      $availabilityRepository,
        private ParameterRepository         $parameterRepository,
        private ParameterColourNameResolver $colourNameResolver,
        private TranslationBatch            $translationBatch,
    ) {}

    /**
     * Loads the products that are still lazy.
     *
     * @param array<?Product> $products
     *
     * @return list<Product>
     */
    public function loadProducts(array $products): array
    {
        $unloaded = array_filter($products, $this->entityManager->isUninitializedObject(...));

        return $this->withoutListener(
            ProductEventListener::class,
            fn () => $this->loadReferences($products),
            fn (array $loaded) => $this->setListenerValues(
                array_filter($loaded, static fn (Product $product) => in_array($product, $unloaded, true)),
            ),
        );
    }

    /**
     * Like loadProducts(), for products that a query of the caller finds.
     *
     * @param callable(): list<Product> $find
     *
     * @return list<Product>
     */
    public function findProducts(callable $find): array
    {
        return $this->withoutListener(
            ProductEventListener::class,
            fn () => $this->translationBatch->load($find),
            $this->setListenerValues(...),
        );
    }

    /**
     * @param list<ProductVariant> $variants
     *
     * @return list<Parameter> with their groups loaded too
     */
    public function loadParameters(array $variants): array
    {
        return $this->withoutListener(
            ParameterEventListener::class,
            function () use ($variants): array {
                $this->loadCollection(ProductVariant::class, $variants, 'parameters');

                return array_merge(...array_map(
                    static fn (ProductVariant $variant) => $variant->getParameters()->toArray(),
                    $variants,
                ));
            },
            function (array $parameters): void {
                $this->loadReferences(array_map(static fn (Parameter $parameter) => $parameter->getParameterGroup(), $parameters));
                if ($this->wantsColourNames()) { // only shops that want colour names register it
                    $this->colourNameResolver->resolve($parameters);
                }
            },
        );
    }

    /**
     * Loads entities of one class that are still lazy.
     *
     * @template T of object
     *
     * @param array<?T> $entities
     *
     * @return list<T> without duplicates and without those a filter hides, which stay lazy
     */
    public function loadReferences(array $entities): array
    {
        $unique = [];
        $unloadedIds = [];
        foreach (array_filter($entities) as $entity) {
            $metadata = $this->entityManager->getClassMetadata($entity::class);
            $id = $metadata->getIdentifierValues($entity)['id'] ?? null;
            $unique[spl_object_id($entity)] = $entity;
            if ($id !== null && $this->entityManager->isUninitializedObject($entity)) {
                $unloadedIds[$metadata->getName()][$id] = $id;
            }
        }

        foreach ($unloadedIds as $class => $ids) {
            $this->translationBatch->load(
                fn () => $this->entityManager->getRepository($class)->findBy(['id' => array_values($ids)]),
            );
        }

        return array_values(array_filter(
            $unique,
            fn (object $entity) => !$this->entityManager->isUninitializedObject($entity),
        ));
    }

    /**
     * @param class-string $class
     * @param list<Product>|list<ProductVariant> $owners
     * @param ?string $itemRelation a to-one relation of the items to join, for an inverse side of a one-to-one, which
     *                              Doctrine would otherwise query for every item
     */
    public function loadCollection(string $class, array $owners, string $collection, ?string $itemRelation = null): void
    {
        $metadata = $this->entityManager->getClassMetadata($class);
        $owners = array_filter($owners, static function (object $owner) use ($metadata, $collection): bool {
            $items = $metadata->getFieldValue($owner, $collection);

            return $items instanceof PersistentCollection && !$items->isInitialized();
        });
        if ($owners === []) {
            return;
        }

        $selectRelation = $itemRelation === null ? '' : ', relation';
        $joinRelation = $itemRelation === null ? '' : "LEFT JOIN item.$itemRelation relation";
        // By id, the order in which the collection loads on its own
        $this->translationBatch->load(
            fn () => $this->entityManager->createQuery(
                "SELECT owner, item $selectRelation FROM $class owner LEFT JOIN owner.$collection item $joinRelation WHERE owner.id IN (:ids) ORDER BY item.id",
            )
                ->setParameter('ids', array_map(static fn (Product|ProductVariant $owner) => $owner->getId(), array_values($owners)))
                ->getResult(),
        );
    }

    /**
     * ProductEventListener runs two queries per product it sees loaded. This sets the same values with two in total.
     *
     * @param array<Product> $products
     */
    private function setListenerValues(array $products): void
    {
        if ($products === []) {
            return;
        }

        $ids = array_map(static fn (Product $product) => $product->getId(), array_values($products));
        $currencySymbol = $this->currencyManager->get()->getSymbol();
        $availabilities = $this->availabilityRepository->getAvailabilityForProductIds($ids);
        $parameters = $this->parameterRepository->calculateParametersForProductIds($ids);
        foreach ($products as $product) {
            $product->setCurrencySymbol($currencySymbol);
            $product->setAvailability($availabilities[$product->getId()] ?? null);
            $product->setParameters($parameters[$product->getId()] ?? []);
        }
    }

    private function wantsColourNames(): bool
    {
        foreach ($this->entityManager->getEventManager()->getListeners(Events::postLoad) as $listener) {
            if ($listener instanceof ParameterEventListener) {
                return true;
            }
        }

        return false;
    }

    /**
     * Loads entities with a postLoad listener off, then does its work in one go. When the listener was already off,
     * somebody does not want its values, so $afterwards does not run.
     *
     * @template T
     *
     * @param class-string     $listener
     * @param callable(): T    $load
     * @param callable(T): void $afterwards
     *
     * @return T
     */
    private function withoutListener(string $listener, callable $load, callable $afterwards): mixed
    {
        if ($this->listenerManager->isDisabled($listener)) {
            return $load();
        }

        $this->listenerManager->disable($listener);
        try {
            $loaded = $load();
        } finally {
            $this->listenerManager->enable($listener);
        }
        $afterwards($loaded);

        return $loaded;
    }
}

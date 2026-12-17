<?php

namespace Greendot\EshopBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\PersistentCollection;
use Greendot\EshopBundle\Entity\Project\Parameter;
use Greendot\EshopBundle\Entity\Project\Product;
use Greendot\EshopBundle\Entity\Project\ProductParameterGroup;
use Greendot\EshopBundle\Entity\Project\ProductVariant;
use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\EventSubscriber\ParameterEventListener;
use Greendot\EshopBundle\EventSubscriber\ProductEventListener;
use Greendot\EshopBundle\Repository\Project\AvailabilityRepository;
use Greendot\EshopBundle\Repository\Project\ParameterRepository;

/**
 * Loads what the `purchase:read` JSON shows of a purchase's lines in a fixed number of queries. Loaded lazily, every
 * line costs about seven.
 *
 * Only fills in what is not loaded yet. To-one relations are loaded by id and never joined: a Doctrine filter
 * (e.g. ProductActiveFilter) applies to joins too, and would turn a hidden product into a missing one.
 */
final readonly class PurchaseLinesLoader
{
    public function __construct(
        private EntityManagerInterface      $entityManager,
        private ListenerManager             $listenerManager,
        private CurrencyManager             $currencyManager,
        private AvailabilityRepository      $availabilityRepository,
        private ParameterRepository         $parameterRepository,
        private ParameterColourNameResolver $colourNameResolver,
    ) {}

    public function load(Purchase $purchase): void
    {
        $variants = [];
        foreach ($purchase->getProductVariants() as $line) {
            $variants[] = $line->getProductVariant();
        }
        $variants = $this->loadReferences($variants);
        $products = $this->loadProducts(array_map(static fn (ProductVariant $variant) => $variant->getProduct(), $variants));

        $this->loadReferences([
            ...array_map(static fn (ProductVariant $variant) => $variant->getUpload(), $variants),
            ...array_map(static fn (Product $product) => $product->getUpload(), $products),
        ]);

        // One collection per query: joined together, their rows would multiply
        $this->loadCollection(Product::class, $products, 'productUploadGroups');
        $this->loadCollection(Product::class, $products, 'productParameterGroups');
        $this->withoutListener(
            ParameterEventListener::class,
            fn () => $this->loadCollection(ProductVariant::class, $variants, 'parameters'),
            function () use ($variants, $products): void {
                $parameters = array_merge(...array_map(
                    static fn (ProductVariant $variant) => $variant->getParameters()->toArray(),
                    $variants,
                ));
                $this->loadReferences([
                    ...array_map(static fn (Parameter $parameter) => $parameter->getParameterGroup(), $parameters),
                    ...array_map(
                        static fn (ProductParameterGroup $group) => $group->getParameterGroup(),
                        array_merge(...array_map(
                            static fn (Product $product) => $product->getProductParameterGroups()->toArray(),
                            $products,
                        )),
                    ),
                ]);
                if ($this->showsColourNames()) {
                    $this->colourNameResolver->resolve($parameters);
                }
            },
        );
    }

    /**
     * ParameterEventListener sets the colour names, and only shops that want them register it.
     */
    private function showsColourNames(): bool
    {
        foreach ($this->entityManager->getEventManager()->getListeners(Events::postLoad) as $listener) {
            if ($listener instanceof ParameterEventListener) {
                return true;
            }
        }

        return false;
    }

    /**
     * ProductEventListener runs two queries per product it sees loaded. This sets the same values with two in total.
     *
     * @param array<?Product> $products
     *
     * @return list<Product>
     */
    private function loadProducts(array $products): array
    {
        $unloaded = array_filter($products, $this->entityManager->isUninitializedObject(...));

        return $this->withoutListener(
            ProductEventListener::class,
            fn () => $this->loadReferences($products),
            function (array $loaded) use ($unloaded): void {
                $products = array_filter($loaded, static fn (Product $product) => in_array($product, $unloaded, true));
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
    private function loadReferences(array $entities): array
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
            $this->entityManager->getRepository($class)->findBy(['id' => array_values($ids)]);
        }

        return array_values(array_filter(
            $unique,
            fn (object $entity) => !$this->entityManager->isUninitializedObject($entity),
        ));
    }

    /**
     * @param class-string $class
     * @param list<Product>|list<ProductVariant> $owners
     */
    private function loadCollection(string $class, array $owners, string $collection): void
    {
        $metadata = $this->entityManager->getClassMetadata($class);
        $owners = array_filter($owners, static function (object $owner) use ($metadata, $collection): bool {
            $items = $metadata->getFieldValue($owner, $collection);

            return $items instanceof PersistentCollection && !$items->isInitialized();
        });
        if ($owners === []) {
            return;
        }

        // By id, the order in which the collection loads on its own
        $this->entityManager->createQuery(
            "SELECT owner, item FROM $class owner LEFT JOIN owner.$collection item WHERE owner.id IN (:ids) ORDER BY item.id"
        )
            ->setParameter('ids', array_map(static fn (Product|ProductVariant $owner) => $owner->getId(), array_values($owners)))
            ->getResult();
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

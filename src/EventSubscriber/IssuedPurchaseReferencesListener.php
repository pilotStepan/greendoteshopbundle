<?php

declare(strict_types=1);

namespace Greendot\EshopBundle\EventSubscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Events;
use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\Entity\Project\PurchaseProductVariant;

/**
 * A purchase must keep loading after the catalog hides something it references.
 *
 * Doctrine SQL filters apply to every query, including the one that initializes a lazy reference, so
 * `$purchase->getTransportation()->getName()` throws EntityNotFoundException once that transportation is
 * disabled: in invoices, e-mails, parcels, the CMS API, anywhere. This listener initializes such references
 * with only the filters that hide them suspended, as soon as a purchase or its lines are loaded:
 *
 * - An issued purchase is a record, so everything it references loads (a disabled transportation or payment type,
 *   a soft-deleted currency).
 * - Lines load their variant and product in carts and wishlists too. Otherwise a product deactivated while it is in
 *   a cart breaks the whole cart, and the shopper cannot even remove it. PurchaseProductVariant::isAvailable() is
 *   false for it, which blocks the checkout.
 * - A cart's transportation and payment type are left alone: the storefront must not offer what the catalog hides.
 *
 * It covers every enabled filter, the bundle's and the tenant's, except filters with parameters: those scope
 * data (tenancy, locale) rather than hide catalog rows.
 *
 * Only to-one references are covered. A DQL join on a filtered entity still applies the filter to the join.
 */
#[AsEntityListener(event: Events::postLoad, method: 'postLoadPurchase', entity: Purchase::class)]
#[AsEntityListener(event: Events::postLoad, method: 'postLoadPurchaseProductVariant', entity: PurchaseProductVariant::class)]
final class IssuedPurchaseReferencesListener
{
    /**
     * How far references are followed: PurchaseProductVariant -> ProductVariant -> Product.
     */
    private const MAX_DEPTH = 2;

    private const NO_PARAMETERS = 'a:0:{}';

    /** @var \WeakMap<PurchaseProductVariant, true> */
    private \WeakMap $handledLines;

    public function __construct()
    {
        $this->handledLines = new \WeakMap();
    }

    public function postLoadPurchase(Purchase $purchase, PostLoadEventArgs $args): void
    {
        if (!$purchase->isIssued()) {
            return;
        }

        $this->loadHiddenReferences(Purchase::class, [$purchase], $args->getObjectManager(), self::MAX_DEPTH);
    }

    /**
     * Doctrine loads all lines of a purchase before it announces the first one, so the first call handles them all.
     */
    public function postLoadPurchaseProductVariant(PurchaseProductVariant $line, PostLoadEventArgs $args): void
    {
        if (isset($this->handledLines[$line])) {
            return;
        }

        $em = $args->getObjectManager();
        $lines = [$line];
        foreach ($em->getUnitOfWork()->getIdentityMap()[PurchaseProductVariant::class] ?? [] as $other) {
            if ($other instanceof PurchaseProductVariant
                && $other !== $line
                && !isset($this->handledLines[$other])
                && !$em->isUninitializedObject($other)
            ) {
                $lines[] = $other;
            }
        }
        foreach ($lines as $handled) {
            $this->handledLines[$handled] = true;
        }

        $this->loadHiddenReferences(PurchaseProductVariant::class, $lines, $em, self::MAX_DEPTH);
    }

    /**
     * References that lead further are loaded whether hidden or not. At the last step only the hidden ones are.
     *
     * @param class-string $class
     * @param list<object> $entities
     */
    private function loadHiddenReferences(string $class, array $entities, EntityManagerInterface $em, int $depth): void
    {
        $metadata = $em->getClassMetadata($class);

        foreach ($metadata->getAssociationNames() as $field) {
            if (!$metadata->isSingleValuedAssociation($field)) {
                continue;
            }

            $target = $metadata->getAssociationTargetClass($field);
            $hidingFilters = $this->filtersHiding($target, $em);
            if ($hidingFilters === []) {
                continue;
            }

            $references = [];
            foreach ($entities as $entity) {
                $reference = $metadata->getFieldValue($entity, $field);
                if (is_object($reference)) {
                    $references[spl_object_id($reference)] = $reference;
                }
            }

            $ids = $this->unloadedIds($references, $em);
            if ($depth === 1) {
                $ids = $this->hiddenIds($target, $ids, $em);
            }
            $this->loadWithout($target, $ids, $hidingFilters, $em);

            if ($depth > 1) {
                // Rows that are really gone stay lazy: they fail where they are used
                $loaded = array_filter($references, static fn (object $reference) => !$em->isUninitializedObject($reference));
                $this->loadHiddenReferences($target, array_values($loaded), $em, $depth - 1);
            }
        }
    }

    /**
     * @param array<object> $references
     *
     * @return list<mixed>
     */
    private function unloadedIds(array $references, EntityManagerInterface $em): array
    {
        $ids = [];
        foreach ($references as $reference) {
            if ($em->isUninitializedObject($reference)) {
                $ids[] = $em->getUnitOfWork()->getSingleIdentifierValue($reference);
            }
        }

        return $ids;
    }

    /**
     * @param class-string $class
     * @param list<mixed>  $ids
     *
     * @return list<mixed>
     */
    private function hiddenIds(string $class, array $ids, EntityManagerInterface $em): array
    {
        if ($ids === []) {
            return [];
        }

        $idField = $em->getClassMetadata($class)->getSingleIdentifierFieldName();
        $visibleIds = $em->createQuery("SELECT entity.$idField FROM $class entity WHERE entity.$idField IN (:ids)")
            ->setParameter('ids', $ids)
            ->getSingleColumnResult();

        return array_values(array_diff($ids, $visibleIds));
    }

    /**
     * @param class-string $class
     * @param list<mixed>  $ids
     * @param list<string> $filterNames
     */
    private function loadWithout(string $class, array $ids, array $filterNames, EntityManagerInterface $em): void
    {
        if ($ids === []) {
            return;
        }

        $filters = $em->getFilters();
        foreach ($filterNames as $name) {
            $filters->suspend($name);
        }

        try {
            $em->getRepository($class)->findBy([$em->getClassMetadata($class)->getSingleIdentifierFieldName() => $ids]);
        } finally {
            foreach ($filterNames as $name) {
                $filters->restore($name);
            }
        }
    }

    /**
     * @param class-string $class
     *
     * @return list<string> names of the enabled, parameterless filters that hide rows of $class
     */
    private function filtersHiding(string $class, EntityManagerInterface $em): array
    {
        $targetMetadata = $em->getClassMetadata($class);
        $names = [];
        foreach ($em->getFilters()->getEnabledFilters() as $name => $filter) {
            if ((string) $filter === self::NO_PARAMETERS
                && $filter->addFilterConstraint($targetMetadata, 't') !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }
}

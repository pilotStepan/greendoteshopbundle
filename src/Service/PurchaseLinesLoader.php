<?php

namespace Greendot\EshopBundle\Service;

use Greendot\EshopBundle\Entity\Project\Product;
use Greendot\EshopBundle\Entity\Project\ProductParameterGroup;
use Greendot\EshopBundle\Entity\Project\ProductVariant;
use Greendot\EshopBundle\Entity\Project\Purchase;

/**
 * Loads what the `purchase:read` JSON shows of a purchase's lines in a fixed number of queries. Loaded lazily, every
 * line costs about seven.
 */
final readonly class PurchaseLinesLoader
{
    public function __construct(
        private BatchLoader $batchLoader,
    ) {}

    public function load(Purchase $purchase): void
    {
        $variants = [];
        foreach ($purchase->getProductVariants() as $line) {
            $variants[] = $line->getProductVariant();
        }
        $variants = $this->batchLoader->loadReferences($variants);
        $products = $this->batchLoader->loadProducts(array_map(static fn (ProductVariant $variant) => $variant->getProduct(), $variants));

        $this->batchLoader->loadReferences([
            ...array_map(static fn (ProductVariant $variant) => $variant->getUpload(), $variants),
            ...array_map(static fn (ProductVariant $variant) => $variant->getAvailability(), $variants),
            ...array_map(static fn (Product $product) => $product->getUpload(), $products),
        ]);

        // One collection per query: joined together, their rows would multiply
        $this->batchLoader->loadCollection(Product::class, $products, 'productUploadGroups');
        $this->batchLoader->loadCollection(Product::class, $products, 'productParameterGroups');
        $this->batchLoader->loadReferences(array_map(
            static fn (ProductParameterGroup $group) => $group->getParameterGroup(),
            array_merge(...array_map(
                static fn (Product $product) => $product->getProductParameterGroups()->toArray(),
                $products,
            )),
        ));
        $this->batchLoader->loadParameters($variants);
    }
}

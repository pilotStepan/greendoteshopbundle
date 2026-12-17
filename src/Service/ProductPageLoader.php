<?php

namespace Greendot\EshopBundle\Service;

use Greendot\EshopBundle\Entity\Project\Product;
use Greendot\EshopBundle\Entity\Project\ProductProduct;

/**
 * Loads what a product page shows in its analytics, structured data and related products, so that neither the number
 * of variants nor that of related products adds queries for them.
 */
final readonly class ProductPageLoader
{
    public function __construct(
        private BatchLoader       $batchLoader,
        private ProductListLoader $productListLoader,
    ) {}

    public function load(Product $product): void
    {
        // Links to hidden products are left out by ProductProductActiveFilter
        $this->batchLoader->loadProducts(
            $product->getChildrenProducts()->map(static fn (ProductProduct $link) => $link->getChildrenProduct())->getValues(),
        );
        // Last, because it remembers prices only for the current second
        $this->productListLoader->loadDetails([$product]);
    }
}

<?php

namespace Greendot\EshopBundle\Service;

use Greendot\EshopBundle\Entity\Project\Product;
use Greendot\EshopBundle\Entity\Project\ProductParameterGroup;
use Greendot\EshopBundle\Entity\Project\ProductProduct;
use Greendot\EshopBundle\Entity\Project\ProductVariant;
use Greendot\EshopBundle\Repository\Project\PriceRepository;

/**
 * Loads what the API shows of related products (group product_product:read) in a fixed number of queries. Loaded
 * lazily, every product costs about ten and every variant about eight. Pricing still queries each product's cheapest
 * price.
 */
final readonly class RelatedProductLoader
{
    public function __construct(
        private BatchLoader     $batchLoader,
        private PriceRepository $priceRepository,
    ) {}

    /**
     * @param list<ProductProduct> $links
     */
    public function load(array $links): void
    {
        // The response contains the parent product too
        $products = $this->batchLoader->loadProducts([
            ...array_map(static fn (ProductProduct $link) => $link->getParentProduct(), $links),
            ...array_map(static fn (ProductProduct $link) => $link->getChildrenProduct(), $links),
        ]);
        if ($products === []) {
            return;
        }

        $this->batchLoader->loadCollection(Product::class, $products, 'productVariants');
        $this->batchLoader->loadCollection(Product::class, $products, 'labels');
        $this->batchLoader->loadCollection(Product::class, $products, 'productParameterGroups');
        $variants = array_merge(...array_map(
            static fn (Product $product) => $product->getProductVariants()->getValues(),
            $products,
        ));
        $parameterGroups = array_merge(...array_map(
            static fn (Product $product) => $product->getProductParameterGroups()->getValues(),
            $products,
        ));

        $this->batchLoader->loadReferences([
            ...array_map(static fn (Product $product) => $product->getProducer(), $products),
            ...array_map(static fn (Product $product) => $product->getUpload(), $products),
            ...array_map(static fn (ProductParameterGroup $group) => $group->getParameterGroup(), $parameterGroups),
            ...array_map(static fn (ProductVariant $variant) => $variant->getAvailability(), $variants),
        ]);
        $this->batchLoader->loadParameters($variants);
        $this->batchLoader->loadCollection(ProductVariant::class, $variants, 'price', 'purchaseProductVariant');
        // Last, because the prices are remembered only for the current second
        $this->priceRepository->rememberPrices(
            array_map(static fn (ProductVariant $variant) => $variant->getId(), $variants),
            new \DateTime(),
        );
    }
}

<?php

namespace Greendot\EshopBundle\Service;

use Greendot\EshopBundle\Entity\Project\Product;
use Greendot\EshopBundle\Entity\Project\ProductVariant;
use Greendot\EshopBundle\Repository\Project\PriceRepository;
use Greendot\EshopBundle\Repository\Project\ReviewRepository;

/**
 * Loads what a list of products shows (variants, prices, images, producers, parameters, ratings) in a fixed number of
 * queries. Loaded lazily, every product costs about ten, and more in a translated language.
 */
final readonly class ProductListLoader
{
    public function __construct(
        private BatchLoader      $batchLoader,
        private PriceRepository  $priceRepository,
        private ReviewRepository $reviewRepository,
    ) {}

    /**
     * @param callable(): list<Product> $find the query that finds the products
     *
     * @return list<Product>
     */
    public function load(callable $find): array
    {
        $products = $this->batchLoader->findProducts($find);
        $this->loadDetails($products);

        return $products;
    }

    /**
     * Like load(), for products that are already loaded.
     *
     * @param list<Product> $products
     */
    public function loadDetails(array $products): void
    {
        if ($products === []) {
            return;
        }

        $this->batchLoader->loadCollection(Product::class, $products, 'productVariants');
        $variants = array_merge(...array_map(
            static fn (Product $product) => $product->getProductVariants()->getValues(),
            $products,
        ));

        $this->batchLoader->loadReferences([
            ...array_map(static fn (Product $product) => $product->getProducer(), $products),
            ...array_map(static fn (Product $product) => $product->getUpload(), $products),
            ...array_map(static fn (ProductVariant $variant) => $variant->getUpload(), $variants),
            ...array_map(static fn (ProductVariant $variant) => $variant->getAvailability(), $variants),
        ]);
        $this->batchLoader->loadParameters($variants);
        $this->reviewRepository->rememberRatings(array_map(static fn (Product $product) => $product->getId(), $products));
        // Last, because the prices are remembered only for the current second
        $this->priceRepository->rememberPrices(
            array_map(static fn (ProductVariant $variant) => $variant->getId(), $variants),
            new \DateTime(),
        );
    }
}

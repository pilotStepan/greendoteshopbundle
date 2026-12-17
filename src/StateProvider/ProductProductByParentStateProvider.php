<?php

namespace Greendot\EshopBundle\StateProvider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Greendot\EshopBundle\Dto\ProductVariantPriceContext;
use Greendot\EshopBundle\Repository\Project\ProductProductRepository;
use Greendot\EshopBundle\Repository\Project\ProductRepository;
use Greendot\EshopBundle\Service\CurrencyManager;
use Greendot\EshopBundle\Service\Price\CalculatedPricesService;
use Greendot\EshopBundle\Service\RelatedProductLoader;

class ProductProductByParentStateProvider implements ProviderInterface
{
    public function __construct(
        private CalculatedPricesService     $calculatedPricesService,
        private ProductProductRepository    $productProductRepository,
        private ProductRepository           $productRepository,
        private CurrencyManager             $currencyManager,
        private RelatedProductLoader        $relatedProductLoader,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {

        $parentProductId = $uriVariables['id'];
        $parentProduct = $this->productRepository->find($parentProductId);
        $productProducts = $this->productProductRepository->findBy(['parentProduct'=>$parentProductId]);
        $this->relatedProductLoader->load($productProducts);

        $currency = $this->currencyManager->get();
        $firstLinks = [];
        foreach($productProducts as $productProduct) {
            // A product linked twice gets the discount of its first link. Given only the parent, every price would query it.
            $link = $firstLinks[$productProduct->getChildrenProduct()->getId()] ??= $productProduct;
            $context = new ProductVariantPriceContext(
                currencyOrConversionRate: $currency,
                parentProduct: $parentProduct === null ? null : $link,
            );
            $productProduct->setChildrenProduct( $this->calculatedPricesService->makeCalculatedPricesForProductWithVariants($productProduct->getChildrenProduct(), $context));
        }

        return $productProducts;
    }
}
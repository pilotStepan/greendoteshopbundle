<?php

namespace Greendot\EshopBundle\Service\Price;

use Doctrine\ORM\EntityManagerInterface;
use Greendot\EshopBundle\Dto\calculatedPrices\AdditionalPurchaseCostMatrix;
use Greendot\EshopBundle\Dto\calculatedPrices\PurchaseCalculatedMoneyMatrix;
use Greendot\EshopBundle\Dto\calculatedPrices\PurchaseCalculatedPricesMatrix;
use Greendot\EshopBundle\Dto\calculatedPrices\ServiceCalculatedPrices;
use Greendot\EshopBundle\Dto\calculatedPrices\VariantCalculatedMoneyMatrix;
use Greendot\EshopBundle\Dto\calculatedPrices\VariantCalculatedPricesMatrix;
use Greendot\EshopBundle\Dto\ProductVariantPriceContext;
use Greendot\EshopBundle\Entity\Project\Price;
use Greendot\EshopBundle\Entity\Project\PaymentType;
use Greendot\EshopBundle\Entity\Project\Product;
use Greendot\EshopBundle\Entity\Project\Transportation;
use Greendot\EshopBundle\Service\CurrencyManager;
use Greendot\EshopBundle\Entity\Project\ProductVariant;
use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\Entity\Project\PurchaseProductVariant;
use Greendot\EshopBundle\Enum\DiscountCalculationType;
use Greendot\EshopBundle\Enum\VatCalculationType;
use Greendot\EshopBundle\Repository\Project\PriceRepository;

//DO NOT MAKE FINAL!!!!
class CalculatedPricesService
{
    public function __construct(
        private readonly ProductVariantPriceFactory $productVariantPriceFactory,
        private readonly PurchasePriceFactory       $purchasePriceFactory,
        private readonly CurrencyManager            $currencyManager,
        private readonly PriceRepository            $priceRepository,
        private readonly ServiceCalculationUtils    $serviceCalculationUtils,
        private readonly EntityManagerInterface     $entityManager,
    ) {}

    /**
     * Sets the calculated prices collection for variant for all unique minimal amounts
     */
    public function makeCalculatedPricesForProductVariant(
        ProductVariant              $variant,
        ?ProductVariantPriceContext $context = null,
    ): ProductVariant
    {
        if (!empty($variant->getCalculatedPrices())) {
            return $variant;
        }

        $context = $this->resolveVariantContext($context);

        $productVariantPrice = $this->productVariantPriceFactory->createFromContext(
            pv: $variant,
            context: $context
        );

        if (!$productVariantPrice) {
            return $variant;
        }

        $amounts = $this->priceRepository->getUniqueMinimalAmounts($variant);

        $calculatedPricesCollection = $this->createVariantCalculatedPricesCollection($productVariantPrice, $amounts);
        
        $variant->setCalculatedPrices($calculatedPricesCollection);
        return $variant;
    }


    /**
     * Sets the calculated prices matrix for product from the cheapest variant.
     */
     public function makeCalculatedPricesForProduct(
        Product $product,
        ?ProductVariantPriceContext $context = null,
        ?Price $cheapestPrice = null,
    ) : Product
    {
        if (!empty($product->getCalculatedPrices())){
            return $product;
        }
        $context = $this->resolveVariantContext($context);

        if (!$cheapestPrice) {
            $cheapestPrice = $this->priceRepository->findCheapestPriceForProduct($product);
        }

        if (!$cheapestPrice) {
            return $product;
        }

        $productVariantPrice = $this->productVariantPriceFactory->entityLoadFromContext($cheapestPrice, $context);

        if (!$productVariantPrice)
        {
            return $product;
        }

        $calculatedPricesMatrix = $this->createVariantCalculatedPricesMatrix($productVariantPrice);

        $product->setCalculatedPrices((array)$calculatedPricesMatrix);
        return $product;
    }

    /**
     * Calls makeCalculatedPrices functions on product and its variants.
     */
    public function makeCalculatedPricesForProductWithVariants(
        Product                     $product,
        ?ProductVariantPriceContext $context = null,
    ): Product
    {
        $context = $this->resolveVariantContext($context);

        $this->makeCalculatedPricesForProduct($product, $context);
        foreach ($product->getProductVariants() as $variant) {
            $this->makeCalculatedPricesForProductVariant($variant, $context);
        }

        return $product;
    }


    public function makeCalculatedPricesForPurchase(Purchase $purchase): Purchase
    {
        if (!empty($purchase->getCalculatedPrices())) {
            return $purchase;
        }

        $displayCurrency = $this->currencyManager->get();
        $purchaseCurrency = $this->currencyManager->getForPurchase($purchase);

        $purchasePrice = $this->purchasePriceFactory->create($purchase, $displayCurrency);

        $calculatedPricesMatrix = $this->createPurchaseCalculatedPricesMatrix($purchasePrice);

        if ($purchase->getTransportation()) $this->makeCalculatedPricesService($purchase->getTransportation(), $purchasePrice);
        if ($purchase->getPaymentType()) $this->makeCalculatedPricesService($purchase->getPaymentType(), $purchasePrice);

        if ($purchaseCurrency !== $displayCurrency) {
            $purchasePrice->setCurrency($purchaseCurrency);
        }
        $calculatedMoneyMatrix = $this->createPurchaseCalculatedMoneyMatrix($purchasePrice);

        $purchase->setCalculatedPrices((array)$calculatedPricesMatrix);
        $purchase->setCalculatedMoney((array)$calculatedMoneyMatrix);

        return $purchase;
    }

    public function makeCalculatedPricesForPurchaseProductVariant(
        PurchaseProductVariant      $purchaseProductVariant,
        ?ProductVariantPriceContext $context = null
    ): PurchaseProductVariant
    {
        if (!empty($purchaseProductVariant->getCalculatedPrices())) {
            return $purchaseProductVariant;
        }
        $context = $this->resolveVariantContext($context);
        // $context->amount = $context->amount ?? $purchaseProductVariant->getAmount();

        $variantPrice = $this->productVariantPriceFactory->createFromContext($purchaseProductVariant, $context);
        $calculatedPricesMatrix = $this->createVariantCalculatedPricesMatrix($variantPrice);

        $purchase = $purchaseProductVariant->getPurchase();
        if ($purchase) {
            $purchaseCurrency = $this->currencyManager->getForPurchase($purchase);
            if ($purchaseCurrency !== $variantPrice->getCurrency()) {
                $variantPrice->setCurrency($purchaseCurrency);
            }
        }
        $calculatedMoneyMatrix = $this->createVariantCalculatedMoneyMatrix($variantPrice);

        $purchaseProductVariant->setCalculatedPrices((array)$calculatedPricesMatrix);
        $purchaseProductVariant->setCalculatedMoney((array)$calculatedMoneyMatrix);
        return $purchaseProductVariant;
    }

    public function makeCalculatedPricesForPurchaseWithVariants(
        Purchase                    $purchase,
        ?ProductVariantPriceContext $context = null
    ): Purchase
    {
        $context = $this->resolveVariantContext($context);

        $this->makeCalculatedPricesForPurchase($purchase);
        foreach ($purchase->getProductVariants() as $purchaseProductVariant) {
            $this->makeCalculatedPricesForPurchaseProductVariant($purchaseProductVariant, $context);
        }

        return $purchase;
    }

    public function makeCalculatedPricesService(
        PaymentType|Transportation  $service,
        Purchase|PurchasePrice|null $purchase = null): PaymentType|Transportation
    {
        if ($purchase instanceof Purchase) {
            $purchase = $this->purchasePriceFactory->create($purchase, $this->currencyManager->get());
        }

        return $service->setCalculatedPrices(
            (array)$this->createServiceCalculatedPricesMatrix($service, $purchase)
        );
    }

    protected function createVariantCalculatedPricesMatrix(ProductVariantPrice $productVariantPrice)
    {
        $priceVat = $productVariantPrice
            ->setVatCalculationType(VatCalculationType::WithVAT)
            ->setDiscountCalculationType(DiscountCalculationType::WithDiscount)
            ->getPiecePrice();

        $priceNoVat = $productVariantPrice
            ->setVatCalculationType(VatCalculationType::WithoutVAT)
            ->setDiscountCalculationType(DiscountCalculationType::WithDiscount)
            ->getPiecePrice();

        $priceVatNoDiscount = $productVariantPrice
            ->setVatCalculationType(VatCalculationType::WithVAT)
            ->setDiscountCalculationType(DiscountCalculationType::WithoutDiscount)
            ->getPiecePrice();

        $priceNoVatNoDiscount = $productVariantPrice
            ->setVatCalculationType(VatCalculationType::WithoutVAT)
            ->setDiscountCalculationType(DiscountCalculationType::WithoutDiscount)
            ->getPiecePrice();


        $totalPriceVat = $productVariantPrice
            ->setVatCalculationType(VatCalculationType::WithVAT)
            ->setDiscountCalculationType(DiscountCalculationType::WithDiscount)
            ->getPrice();

        $totalPriceNoVat = $productVariantPrice
            ->setVatCalculationType(VatCalculationType::WithoutVAT)
            ->setDiscountCalculationType(DiscountCalculationType::WithDiscount)
            ->getPrice();


        $totalPriceVatNoDiscount = $productVariantPrice
            ->setVatCalculationType(VatCalculationType::WithVAT)
            ->setDiscountCalculationType(DiscountCalculationType::WithoutDiscount)
            ->getPrice();

        $totalPriceNoVatNoDiscount = $productVariantPrice
            ->setVatCalculationType(VatCalculationType::WithoutVAT)
            ->setDiscountCalculationType(DiscountCalculationType::WithoutDiscount)
            ->getPrice();

        
        $discountPercentage = $productVariantPrice
            ->setDiscountCalculationType(DiscountCalculationType::WithDiscount)
            ->getDiscountPercentage();

        $productDiscountPercentage = $productVariantPrice
            ->setDiscountCalculationType(DiscountCalculationType::OnlyProductDiscount)
            ->getDiscountPercentage();

        return new VariantCalculatedPricesMatrix(
            priceVat:                   $priceVat,
            priceNoVat:                 $priceNoVat,
            priceVatNoDiscount:         $priceVatNoDiscount,
            priceNoVatNoDiscount:       $priceNoVatNoDiscount,
            totalPriceVat:              $totalPriceVat,
            totalPriceNoVat:            $totalPriceNoVat,
            totalPriceVatNoDiscount:    $totalPriceVatNoDiscount,
            totalPriceNoVatNoDiscount:  $totalPriceNoVatNoDiscount,
            discountPercentage:         $discountPercentage,
            productDiscountPercentage:  $productDiscountPercentage,
        );
    }

    /**
     * Money-typed twin of createVariantCalculatedPricesMatrix(), built from the same
     * calculator by repeating its VAT/discount toggling (the calculator ends in the same
     * final state either way, so calling both builders back-to-back is safe).
     */
    protected function createVariantCalculatedMoneyMatrix(ProductVariantPrice $productVariantPrice): VariantCalculatedMoneyMatrix
    {
        $priceVat = $productVariantPrice
            ->setVatCalculationType(VatCalculationType::WithVAT)
            ->setDiscountCalculationType(DiscountCalculationType::WithDiscount)
            ->getPieceMoney();

        $priceNoVat = $productVariantPrice
            ->setVatCalculationType(VatCalculationType::WithoutVAT)
            ->setDiscountCalculationType(DiscountCalculationType::WithDiscount)
            ->getPieceMoney();

        $priceVatNoDiscount = $productVariantPrice
            ->setVatCalculationType(VatCalculationType::WithVAT)
            ->setDiscountCalculationType(DiscountCalculationType::WithoutDiscount)
            ->getPieceMoney();

        $priceNoVatNoDiscount = $productVariantPrice
            ->setVatCalculationType(VatCalculationType::WithoutVAT)
            ->setDiscountCalculationType(DiscountCalculationType::WithoutDiscount)
            ->getPieceMoney();

        $totalPriceVat = $productVariantPrice
            ->setVatCalculationType(VatCalculationType::WithVAT)
            ->setDiscountCalculationType(DiscountCalculationType::WithDiscount)
            ->getMoney();

        $totalPriceNoVat = $productVariantPrice
            ->setVatCalculationType(VatCalculationType::WithoutVAT)
            ->setDiscountCalculationType(DiscountCalculationType::WithDiscount)
            ->getMoney();

        $totalPriceVatNoDiscount = $productVariantPrice
            ->setVatCalculationType(VatCalculationType::WithVAT)
            ->setDiscountCalculationType(DiscountCalculationType::WithoutDiscount)
            ->getMoney();

        $totalPriceNoVatNoDiscount = $productVariantPrice
            ->setVatCalculationType(VatCalculationType::WithoutVAT)
            ->setDiscountCalculationType(DiscountCalculationType::WithoutDiscount)
            ->getMoney();

        return new VariantCalculatedMoneyMatrix(
            priceVat:                   $priceVat,
            priceNoVat:                 $priceNoVat,
            priceVatNoDiscount:         $priceVatNoDiscount,
            priceNoVatNoDiscount:       $priceNoVatNoDiscount,
            totalPriceVat:              $totalPriceVat,
            totalPriceNoVat:            $totalPriceNoVat,
            totalPriceVatNoDiscount:    $totalPriceVatNoDiscount,
            totalPriceNoVatNoDiscount:  $totalPriceNoVatNoDiscount,
        );
    }

    /**
     * Money-typed twin of createPurchaseCalculatedPricesMatrix(), see note on
     * createVariantCalculatedMoneyMatrix() above about repeating the toggle sequence.
     */
    protected function createPurchaseCalculatedMoneyMatrix(PurchasePrice $purchasePrice): PurchaseCalculatedMoneyMatrix
    {
        $purchasePrice->setVatCalculationType(VatCalculationType::WithVAT)
                      ->setDiscountCalculationType(DiscountCalculationType::WithDiscount);
        $priceVat = $purchasePrice->getMoney(true);
        $priceVatNoServices = $purchasePrice->getMoney(false);

        $purchasePrice->setVatCalculationType(VatCalculationType::WithoutVAT)
                      ->setDiscountCalculationType(DiscountCalculationType::WithDiscount);
        $priceNoVat = $purchasePrice->getMoney(true);
        $priceNoVatNoServices = $purchasePrice->getMoney(false);

        $purchasePrice->setVatCalculationType(VatCalculationType::WithVAT)
                      ->setDiscountCalculationType(DiscountCalculationType::WithoutDiscount);
        $priceVatNoDiscount = $purchasePrice->getMoney(true);
        $priceVatNoDiscountNoServices = $purchasePrice->getMoney(false);

        $purchasePrice->setVatCalculationType(VatCalculationType::WithoutVAT)
                      ->setDiscountCalculationType(DiscountCalculationType::WithoutDiscount);
        $priceNoVatNoDiscount = $purchasePrice->getMoney(true);
        $priceNoVatNoDiscountNoServices = $purchasePrice->getMoney(false);

        return new PurchaseCalculatedMoneyMatrix(
            priceVat:                       $priceVat,
            priceNoVat:                     $priceNoVat,
            priceVatNoDiscount:             $priceVatNoDiscount,
            priceNoVatNoDiscount:           $priceNoVatNoDiscount,
            priceVatNoServices:             $priceVatNoServices,
            priceNoVatNoServices:           $priceNoVatNoServices,
            priceVatNoDiscountNoServices:   $priceVatNoDiscountNoServices,
            priceNoVatNoDiscountNoServices: $priceNoVatNoDiscountNoServices,
        );
    }

    protected function createPurchaseCalculatedPricesMatrix(
        PurchasePrice $purchasePrice
    ): PurchaseCalculatedPricesMatrix
    {
        $additionalPurchaseCosts = new AdditionalPurchaseCostMatrix();

        $purchasePrice->setVatCalculationType(VatCalculationType::WithVAT)
            ->setDiscountCalculationType(DiscountCalculationType::WithDiscount);
        $additionalPurchaseCosts->addFromArray($purchasePrice->getAdditionalCosts(), 'priceVat');
        $priceVat = $purchasePrice->getPrice(true);
        $priceVatNoServices = $purchasePrice->getPrice(false);

        $purchasePrice->setVatCalculationType(VatCalculationType::WithoutVAT)
            ->setDiscountCalculationType(DiscountCalculationType::WithDiscount);
        $additionalPurchaseCosts->addFromArray($purchasePrice->getAdditionalCosts(), 'priceNoVat');
        $priceNoVat = $purchasePrice->getPrice(true);
        $priceNoVatNoServices = $purchasePrice->getPrice(false);


        $purchasePrice->setVatCalculationType(VatCalculationType::WithVAT)
            ->setDiscountCalculationType(DiscountCalculationType::WithoutDiscount);
        $additionalPurchaseCosts->addFromArray($purchasePrice->getAdditionalCosts(), 'priceVatNoDiscount');
        $priceVatNoDiscount = $purchasePrice->getPrice(true);
        $priceVatNoDiscountNoServices = $purchasePrice->getPrice(false);

        $purchasePrice->setVatCalculationType(VatCalculationType::WithoutVAT)
            ->setDiscountCalculationType(DiscountCalculationType::WithoutDiscount);
        $additionalPurchaseCosts->addFromArray($purchasePrice->getAdditionalCosts(), 'priceNoVatNoDiscount');
        $priceNoVatNoDiscount = $purchasePrice->getPrice(true);
        $priceNoVatNoDiscountNoServices = $purchasePrice->getPrice(false);

        return new PurchaseCalculatedPricesMatrix(
            priceVat: $priceVat,
            priceNoVat: $priceNoVat,
            priceVatNoDiscount: $priceVatNoDiscount,
            priceNoVatNoDiscount: $priceNoVatNoDiscount,
            priceVatNoServices: $priceVatNoServices,
            priceNoVatNoServices: $priceNoVatNoServices,
            priceVatNoDiscountNoServices: $priceVatNoDiscountNoServices,
            priceNoVatNoDiscountNoServices: $priceNoVatNoDiscountNoServices,
            additionalPurchaseCosts: $additionalPurchaseCosts->getData()
        );
    }

    protected function createVariantCalculatedPricesCollection(ProductVariantPrice $productVariantPrice, array $amounts): array
    {
        $calculatedPricesCollection = [];

        foreach ($amounts as $minimalAmount) {
            $productVariantPrice->setAmount($minimalAmount);
            $calculatedPricesMatrix = $this->createVariantCalculatedPricesMatrix($productVariantPrice);
            $calculatedPricesCollection[$minimalAmount] = (array)$calculatedPricesMatrix;
        }
        return $calculatedPricesCollection;
    }

    protected function resolveVariantContext(?ProductVariantPriceContext $context): ProductVariantPriceContext
    {
        return $context ?? new ProductVariantPriceContext(
            currencyOrConversionRate: $this->currencyManager->get()
        );
    }

    protected function findCheapestVariantPriceForProduct(
        Product                     $product,
        ?ProductVariantPriceContext $context = null
    ): ?ProductVariantPrice
    {
        $context = $this->resolveVariantContext($context);

        // $cheapestVariantPrice = null;
        // $currentPiecePrice = null;
        // foreach ($product->getProductVariants() as $variant) {

        //     $productVariantPrice = $this->productVariantPriceFactory->createFromContext(
        //         pv: $variant,
        //         context: $context
        //     );

        //     $piecePrice = $productVariantPrice->getPiecePrice();

        //     if (!$currentPiecePrice || $piecePrice < $currentPiecePrice)
        //     {
        //         $currentPiecePrice = $piecePrice;
        //         $cheapestVariantPrice = $productVariantPrice;
        //     }
        // }
        $cheapestPrice = $this->priceRepository->findCheapestPriceForProduct($product);
        if (!$cheapestPrice) {
            return null;
        }

        $cheapestVariantPrice = $this->productVariantPriceFactory->entityLoadFromContext($cheapestPrice, $context);
        return $cheapestVariantPrice;
    }

    protected function createServiceCalculatedPricesMatrix(
        PaymentType|Transportation  $service,
        PurchasePrice|null $purchase = null
    ): ServiceCalculatedPrices
    {
        $serviceCalculatedPrices = new ServiceCalculatedPrices();
        if (!$purchase) {
            $currency = $this->currencyManager->get();
            $serviceCalculatedPrices->priceNoVat = $this->serviceCalculationUtils->calculateServicePrice($service, $currency, VatCalculationType::WithoutVAT);
            $serviceCalculatedPrices->priceVat = $this->serviceCalculationUtils->calculateServicePrice($service, $currency, VatCalculationType::WithVAT);
            return $serviceCalculatedPrices;
        }

        $fn = match ($this->entityManager->getMetadataFactory()->getMetadataFor(get_class($service))->getName()) {
            Transportation::class => 'getTransportationPrice',
            PaymentType::class => 'getPaymentPrice',
            default => throw new \LogicException(sprintf('No service price for %s.', get_class($service))),
        };
        $purchase->setVatCalculationType(VatCalculationType::WithoutVAT);
        $serviceCalculatedPrices->priceNoVat = $purchase->$fn();

        $purchase->setVatCalculationType(VatCalculationType::WithVAT);
        $serviceCalculatedPrices->priceVat = $purchase->$fn();

        return $serviceCalculatedPrices;
    }
}
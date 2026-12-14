<?php

namespace Greendot\EshopBundle\Tests\Service\Price;

use Greendot\EshopBundle\Entity\Project\ConversionRate;
use Greendot\EshopBundle\Entity\Project\Settings;
use Greendot\EshopBundle\Repository\Project\ConversionRateRepository;
use Greendot\EshopBundle\Repository\Project\ProductProductRepository;
use Greendot\EshopBundle\Service\Price\ServiceCalculationUtils;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use PHPUnit\Framework\MockObject\MockObject;
use Greendot\EshopBundle\Entity\Project\Client;
use Doctrine\Common\Collections\ArrayCollection;
use Greendot\EshopBundle\Entity\Project\Currency;
use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\Service\DiscountService;
use Greendot\EshopBundle\Service\Price\PriceUtils;
use Greendot\EshopBundle\Service\Price\PurchasePrice;
use Greendot\EshopBundle\Entity\Project\ClientDiscount;
use Greendot\EshopBundle\Entity\Project\ProductVariant;
use Greendot\EshopBundle\Enum\VatCalculationType as VatCalc;
use Greendot\EshopBundle\Service\Price\ProductVariantPrice;
use Greendot\EshopBundle\Repository\Project\PriceRepository;
use Greendot\EshopBundle\Entity\Project\PurchaseProductVariant;
use Greendot\EshopBundle\Repository\Project\CurrencyRepository;
use Greendot\EshopBundle\Repository\Project\SettingsRepository;
use Greendot\EshopBundle\Enum\DiscountCalculationType as DiscCalc;
use Greendot\EshopBundle\Enum\VoucherCalculationType as VouchCalc;
use Greendot\EshopBundle\Service\Price\Extension\DiscountCombination\DiscountCombinationStrategyInterface;
use Greendot\EshopBundle\Service\Price\Extension\DiscountCombination\HighestDiscountStrategy;
use Greendot\EshopBundle\Service\Price\Extension\DiscountCombination\SumDiscountStrategy;
use Greendot\EshopBundle\Service\Price\ProductVariantPriceFactory;
use Greendot\EshopBundle\Repository\Project\HandlingPriceRepository;
use Greendot\EshopBundle\Service\Price\AdditionalPurchaseCost\AdditionalPurchaseCostFreezePolicy;
use Greendot\EshopBundle\Service\Price\AdditionalPurchaseCost\AdditionalPurchaseCostFreezePolicyInterface;
use Greendot\EshopBundle\Service\Price\AdditionalPurchaseCost\AdditionalPurchaseCostProvider;
use Greendot\EshopBundle\Tests\Service\Price\PriceCalculationFactoryUtil as FactoryUtil;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

abstract class PriceCalculationTestCase extends TestCase
{
    protected PriceUtils $priceUtils;
    protected PriceRepository&MockObject $priceRepository;
    protected Security&MockObject $security;
    protected DiscountService&MockObject $discountService;
    protected CurrencyRepository&MockObject $currencyRepository;
    protected HandlingPriceRepository&MockObject $handlingPriceRepository;
    protected ProductVariantPriceFactory $productVariantPriceFactory;

    protected SettingsRepository&MockObject $settingsRepository;
    protected ServiceCalculationUtils $serviceCalculationUtils;

    protected ParameterBagInterface&MockObject $parameterBag;

    protected ConversionRateRepository&MockObject $conversionRateRepository;

    protected ProductProductRepository&MockObject $productProductRepository;
    protected function setUp(): void
    {
        $this->conversionRateRepository = $this->createMock(ConversionRateRepository::class);
        $this->conversionRateRepository->method('getByDate')
            ->willReturnCallback(function (Currency $currency, ?\DateTime $dateTime = null){
               switch ($currency->getName()){
                   case 'CZK':
                       return (new ConversionRate())->setRate(1)->setCurrency($currency);
                   case 'EUR':

                       return (new ConversionRate())->setRate(0.04)->setCurrency($currency);
                   default:
                       throw new \Exception('Invalid currency name');
               }
            });
        $this->productProductRepository = $this->createMock(ProductProductRepository::class);
        $this->priceUtils = new PriceUtils($this->conversionRateRepository);
        $this->priceRepository = $this->createMock(PriceRepository::class);
        $this->security = $this->createMock(Security::class);
        $this->discountService = $this->createMock(DiscountService::class);
        $this->settingsRepository = $this->createMock(SettingsRepository::class);
        $this->settingsRepository->method('findParameterValueWithName')->with('after_registration_discount')->willReturn(20);
        $this->settingsRepository->method('findOneBy')->with(['name' => 'free_from_price_includes_vat'])->willReturn((new Settings())->setName('free_from_price_includes_vat')->setValue(0));
        $this->handlingPriceRepository = $this->createMock(HandlingPriceRepository::class);
        $this->serviceCalculationUtils = new ServiceCalculationUtils(
            $this->handlingPriceRepository,
            $this->priceUtils,
        );
        // $this->createMock(ServiceCalculationUtils::class);
        $this->currencyRepository = $this->createMock(CurrencyRepository::class);
        $this->currencyRepository->method('findOneBy')
            ->with(['conversionRate' => 1])
            ->willReturn(FactoryUtil::czk())
        ;

        $discountLocator = new \Symfony\Component\DependencyInjection\ServiceLocator([
            'sum'     => fn() => new SumDiscountStrategy(),
            'highest' => fn() => new HighestDiscountStrategy(),
        ]);

        $this->productVariantPriceFactory = new ProductVariantPriceFactory(
            $this->security,
            $this->priceRepository,
            $this->discountService,
            $this->priceUtils,
            $this->settingsRepository,
            $this->productProductRepository,
            $discountLocator,
            'sum',
        );
        $this->parameterBag = $this->createMock(ParameterBagInterface::class);
        $this->parameterBag->method('get')->willReturn(false);
    }

    /**
     * Set up client discount for ProductVariant
     */
    protected function setupClientDiscountForProductVariant(float $clientDiscount): void
    {
        $client = $this->createMock(Client::class);
        $clientDiscountObject = $this->createMock(ClientDiscount::class);

        $clientDiscountObject->method('getDiscount')->willReturn($clientDiscount);
        $this->security->method('getUser')->willReturn($client);
        $this->discountService->method('getValidClientDiscount')->with($client)->willReturn($clientDiscountObject);
    }

    /**
     * Create a ProductVariantPrice instance with all dependencies
     */
    protected function createProductVariantPrice(
        ProductVariant|PurchaseProductVariant    $variant,
        Currency                                 $currency,
        VatCalc                                  $vatType,
        DiscCalc                                 $discCalc,
        ?int                                     $amount,
        ?DiscountCombinationStrategyInterface    $combinationStrategy = null,
    ): ProductVariantPrice
    {
        $afterRegistrationBonus = $this->settingsRepository->findParameterValueWithName('after_registration_discount') ?? 0;
        $conversionRate = $currency->getConversionRates()->first();
        return new ProductVariantPrice(
            $variant,
            $amount,
            $conversionRate,
            $vatType,
            $discCalc,
            $afterRegistrationBonus,
            $this->security,
            $this->priceRepository,
            $this->discountService,
            $this->priceUtils,
            $this->productProductRepository,
            $combinationStrategy ?? new SumDiscountStrategy(),
        );
    }

    protected function createPurchasePrice(
        Purchase $purchase,
        VatCalc  $vatCalc,
        DiscCalc $discCalc,
        Currency $currency,
        ?AdditionalPurchaseCostProvider $additionalPurchaseCostProvider = null,
        ?AdditionalPurchaseCostFreezePolicyInterface $additionalPurchaseCostFreezePolicy = null,
    ): PurchasePrice
    {
        $conversionRate = $currency->getConversionRates()->first();
        $additionalPurchaseCostProvider ??= new AdditionalPurchaseCostProvider([]);
        return new PurchasePrice(
            $purchase,
            $vatCalc,
            $discCalc,
            $currency,
            $conversionRate,
            VouchCalc::WithoutVoucher,
            $this->productVariantPriceFactory,
            $this->priceUtils,
            $this->serviceCalculationUtils,
            $additionalPurchaseCostProvider,
            $this->settingsRepository,
            $additionalPurchaseCostFreezePolicy ?? new AdditionalPurchaseCostFreezePolicy(),
        );
    }

    protected function createPurchase(array $ppv, float|null $clientDiscount, array|null $vouchers): Purchase&MockObject
    {
        $purchase = $this->createMock(Purchase::class);
        $purchaseProductVariants = [];
        $variantPrices = [];

        $variantIndexMap = new \WeakMap();

        foreach ($ppv as $index => $variant) {
            $purchaseProductVariant = $this->createMock(PurchaseProductVariant::class);
            $productVariantMock = $this->createMock(ProductVariant::class);
            $variantIndexMap[$productVariantMock] = $index;

            $purchaseProductVariant->method('getAmount')->willReturn($variant['amount']);
            $purchaseProductVariant->method('getProductVariant')->willReturn($productVariantMock);
            $purchaseProductVariant->method('getPurchase')->willReturn($purchase);

            if (isset($variant['customPrice'])) {
                $purchaseProductVariant->method('getPrice')->willReturn($variant['customPrice']);
            }

            $purchaseProductVariants[] = $purchaseProductVariant;
            if (isset($variant['prices'])) {
                $variantPrices[$index] = $variant['prices'];
            }
        }

        $purchase->method('getProductVariants')->willReturn(new ArrayCollection($purchaseProductVariants));

        $this->priceRepository->method('findPricesByDateAndProductVariantNew')
            ->willReturnCallback(function ($productVariant) use ($variantPrices, $variantIndexMap) {
                if (isset($variantIndexMap[$productVariant]) && isset($variantPrices[$variantIndexMap[$productVariant]])) {
                    return $variantPrices[$variantIndexMap[$productVariant]];
                }
                return [];
            })
        ;

        if ($clientDiscount) {
            $clientDiscountMock = $this->createMock(ClientDiscount::class);
            $clientDiscountMock->method('getDiscount')->willReturn($clientDiscount);
            $purchase->method('getClientDiscount')->willReturn($clientDiscountMock);
        }

        $purchase->method('getPricingDate')->willReturn(new \DateTime('now'));
        $purchase->method('getVouchersUsed')->willReturn(new ArrayCollection($vouchers ?? []));

        return $purchase;
    }
}
<?php

namespace Greendot\EshopBundle\Service\Price;

use Greendot\EshopBundle\Entity\Project\AdditionalPurchaseCost;
use Greendot\EshopBundle\Entity\Project\ConversionRate;
use Greendot\EshopBundle\Entity\Project\Currency;
use Greendot\EshopBundle\Entity\Project\HandlingPrice;
use Greendot\EshopBundle\Entity\Project\PaymentType;
use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\Entity\Project\Settings;
use Greendot\EshopBundle\Entity\Project\Transportation;
use Greendot\EshopBundle\Entity\Project\Voucher;
use Greendot\EshopBundle\Enum\DiscountCalculationType;
use Greendot\EshopBundle\Enum\VatCalculationType;
use Greendot\EshopBundle\Enum\VoucherCalculationType;
use Greendot\EshopBundle\Money\Money;
use Greendot\EshopBundle\Repository\Project\SettingsRepository;
use Greendot\EshopBundle\Service\Price\AdditionalPurchaseCost\AdditionalPurchaseCostFreezePolicy;
use Greendot\EshopBundle\Service\Price\AdditionalPurchaseCost\AdditionalPurchaseCostFreezePolicyInterface;
use Greendot\EshopBundle\Service\Price\AdditionalPurchaseCost\AdditionalPurchaseCostInterface;
use Greendot\EshopBundle\Service\Price\AdditionalPurchaseCost\AdditionalPurchaseCostProvider;

class PurchasePrice
{

    /**
     * @var ProductVariantPrice[]
     */
    private array $productVariantPrices = [];
    private ?float $purchasePrice = null;
    private ?HandlingPrice $transportationHandlingPrice = null;
    private ?float $transportationPrice = null;
    private ?HandlingPrice $paymentHandlingPrice = null;
    private ?float $paymentPrice = null;

    private ?float $additionalPurchasePriceCombined = null;

    /** @var list<array{vat: ?int, price: float}> each applied cost in the default currency, for the per-VAT totals */
    private array $additionalPurchaseCostPrices = [];
    private ConversionRate $defaultConversionRate;

    private float $vouchersValue = 0;
    private array $vouchersUsed = [];

    private float $discountValue = 0;
    private float $discountPercentage = 0;

    private ?float $minPrice = null;

    private bool $freeFromPriceIncludesVat = false;

    private array $additionalPurchaseCostsCalculated = [];

    private array $additionalPurchaseCosts = [];



    public function __construct(
        private Purchase                            $purchase,
        private VatCalculationType                  $vatCalculationType,
        private DiscountCalculationType             $discountCalculationType,
        private Currency                            $currency,
        private ConversionRate                      $conversionRate,
        private VoucherCalculationType              $voucherCalculationType,
        private readonly ProductVariantPriceFactory $productVariantPriceFactory,
        private readonly PriceUtils                 $priceUtils,
        private readonly ServiceCalculationUtils    $serviceCalculationUtils,
        private readonly AdditionalPurchaseCostProvider $additionalPurchaseCostProvider,
        SettingsRepository         $settingsRepository,
        private readonly AdditionalPurchaseCostFreezePolicyInterface $additionalPurchaseCostFreezePolicy = new AdditionalPurchaseCostFreezePolicy(),
    )
    {
        foreach ($this->purchase->getVouchersUsed() as $voucher) {
            $this->vouchersUsed[] = $voucher;
        }
        $dConversionRate = new ConversionRate();
        $dConversionRate->setCurrency($this->currency);
        $dConversionRate->setRate(1);

        $this->defaultConversionRate = $dConversionRate;
        $doesFreeFromPriceIncludesVat = $settingsRepository->findOneBy(['name' => 'free_from_price_includes_vat']);
        if ($doesFreeFromPriceIncludesVat instanceof Settings){
            $doesFreeFromPriceIncludesVat = filter_var($doesFreeFromPriceIncludesVat->getValue(), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
        }else{
            $doesFreeFromPriceIncludesVat = false;
        }

        if (is_bool($doesFreeFromPriceIncludesVat) && $doesFreeFromPriceIncludesVat){
            $this->freeFromPriceIncludesVat = true;
        }

        $this->loadVariants();
        $this->calculateVouchersValue();
    }

    /**
     * Additional purchase costs count as services: they are part of the price only with $includeServices.
     *
     * @deprecated use getMoney() instead
     */
    public function getPrice(bool $includeServices = false, ?float $vat = null, bool $includeAdditionalPurchaseCosts = true): ?float
    {
        $price = $this->purchasePrice;
        if ($vat !== null) {
            $price = $this->getPriceByVat($vat);
        }
        if ($vat !== null) {
            $vat = round($vat);
        }
        if ($includeServices) {
            if ($vat === null){
                $price += $this->transportationPrice;
                $price += $this->paymentPrice;
            }else{
                if ($this->transportationHandlingPrice && $this->transportationHandlingPrice->getVat() == $vat) $price += $this->transportationPrice;
                if ($this->paymentHandlingPrice && $this->paymentHandlingPrice->getVat() == $vat) $price += $this->paymentPrice;
            }
        }
        $price = $this->applyVoucher($price);
        if ($includeServices && $includeAdditionalPurchaseCosts) {
            // after the voucher: a voucher does not pay for additional costs
            foreach ($this->additionalPurchaseCostPrices as $additionalPurchaseCostPrice) {
                if ($vat === null || $additionalPurchaseCostPrice['vat'] == $vat) {
                    $price += $additionalPurchaseCostPrice['price'];
                }
            }
        }

        return $this->priceUtils->convertCurrency($price, $this->conversionRate);
    }

    public function getCurrency(): Currency
    {
        return $this->currency;
    }

    public function getMoney(bool $includeServices = false, ?float $vat = null, bool $includeAdditionalPurchaseCosts = true): Money
    {
        return Money::fromCurrency($this->getPrice($includeServices, $vat, $includeAdditionalPurchaseCosts), $this->currency);
    }

    public function getTransportationMoney(): Money
    {
        return Money::fromCurrency($this->getTransportationPrice(), $this->currency);
    }

    public function getPaymentMoney(): Money
    {
        return Money::fromCurrency($this->getPaymentPrice(), $this->currency);
    }

    public function getVouchersUsedMoney(): Money
    {
        return Money::fromCurrency($this->getVouchersUsedValue(), $this->currency);
    }

    public function getDiscountMoney(): Money
    {
        return Money::fromCurrency($this->discountValue, $this->currency);
    }

    /**
     * @return float|null
     */
    public function getMinPrice(): ?float
    {
        return $this->priceUtils->convertCurrency($this->minPrice, $this->conversionRate);
    }

    /* @deprecated use getTransportationMoney() instead */
    public function getTransportationPrice(): ?float
    {
        if (!$this->transportationPrice) {
            return null;
        }
        return $this->priceUtils->convertCurrency($this->transportationPrice, $this->conversionRate);
    }

    /* @deprecated use getPaymentMoney() instead */
    public function getPaymentPrice(): ?float
    {
        if (!$this->paymentPrice) {
            return null;
        }
        return $this->priceUtils->convertCurrency($this->paymentPrice, $this->conversionRate);
    }

    public function getAdditionalCostsPrice(): ?float
    {
        if ($this->additionalPurchasePriceCombined > 0){
            return $this->priceUtils->convertCurrency($this->additionalPurchasePriceCombined, $this->conversionRate);
        }
        return null;
    }

    /**
     * @return AdditionalPurchaseCostCalculatedPrice[]
     */
    public function getAdditionalCosts(): array
    {
        return $this->additionalPurchaseCostsCalculated;
    }

    /**
     * VAT rates of the applied additional costs, so per-VAT summaries (invoice) can list them.
     *
     * @return list<float>
     */
    public function getAdditionalCostVatPercentages(): array
    {
        $vatPercentages = [];
        foreach ($this->additionalPurchaseCostPrices as $additionalPurchaseCostPrice) {
            if ($additionalPurchaseCostPrice['vat'] !== null) {
                $vatPercentages[] = (float) $additionalPurchaseCostPrice['vat'];
            }
        }

        return array_values(array_unique($vatPercentages));
    }

    /**
     * @return Voucher[]
     */
    public function getVouchersUsed(): array
    {
        return $this->vouchersUsed;
    }

    /* @deprecated use getVouchersUsedMoney() instead */
    public function getVouchersUsedValue(): float
    {
        if ($this->vouchersValue > 0) {
            return $this->priceUtils->convertCurrency($this->vouchersValue, $this->conversionRate);
        }
        return 0;
    }

    public function getDiscountValue(): float
    {
        return $this->discountValue;
    }

    public function getDiscountPercentage(): float
    {
        return $this->discountPercentage;
    }

    public function addVoucher(Voucher $voucher): self
    {
        $this->vouchersUsed[] = $voucher;
        $this->calculateVouchersValue();
        return $this;
    }
    public function setVoucherCalculationType(VoucherCalculationType $voucherCalculationType): self
    {
        $this->voucherCalculationType = $voucherCalculationType;
        return $this;
    }

    /**
     * @param VatCalculationType $vatCalculationType
     * @param bool $force - Forces VatCalculationType change event when isVatExempted is true
     * @return $this
     */
    public function setVatCalculationType(VatCalculationType $vatCalculationType, bool $force = false): self
    {
        if (!$this->purchase->isVatExempted() or $force){
            $this->vatCalculationType = $vatCalculationType;
            $this->recalculatePrices();
        }
        return $this;
    }

    public function setDiscountCalculationType(DiscountCalculationType $discountCalculationType): self
    {
        $this->discountCalculationType = $discountCalculationType;
        $this->recalculatePrices();
        return $this;
    }

    public function setCurrency(Currency $currency): self
    {
        $this->currency = $currency;
        $this->conversionRate = $this->priceUtils->getConversionRate($currency, $this->purchase);
        $this->recalculatePrices();
        return $this;
    }


    private function loadVariants(): void
    {
        foreach ($this->purchase->getProductVariants() as $purchaseProductVariant) {
            $this->productVariantPrices [] = $this->productVariantPriceFactory->create($purchaseProductVariant, $this->conversionRate, null, $this->vatCalculationType, $this->discountCalculationType);
        }
        $this->loadPrice();
    }

    private function recalculatePrices(): void
    {
        foreach ($this->productVariantPrices as $productVariantPrice) {
            $productVariantPrice->setVatCalculationType($this->vatCalculationType);
            $productVariantPrice->setCurrency($this->currency);
            $productVariantPrice->setDiscountCalculationType($this->discountCalculationType);
        }
        $this->loadPrice();
    }

    private function getPriceByVat(float $vat): ?float
    {
        $price = null;
        foreach ($this->productVariantPrices as $productVariantPrice) {

            //basically $productVariantPrice->getVatPercentage() == $vat but with a tolerance for float (edge-case where one value can be 21.0 and the other 20.9999... because of how computers handle floating points)
            if (abs((float)$productVariantPrice->getVatPercentage() - $vat) < 0.001) {
                $price += $productVariantPrice->getPrice(true);
            }
        }
//        return $this->priceUtils->convertCurrency($price, $this->conversionRate);
        return $price;
    }

    private function loadPrice(): void
    {
        $price = null;
        $minPrice = null;
        foreach ($this->productVariantPrices as $productVariantPrice) {
            $price += $productVariantPrice->getPrice(true);
            $minPrice += $productVariantPrice->getMinPrice(true);
        }
        $this->purchasePrice = $price;
        $this->minPrice = $minPrice;
        $this->loadServicePrices();
        $this->loadDiscountValue();
        $this->loadDiscountPercentage();
    }

    private function loadServicePrices(): void
    {
        $purchasePrice = 0;
        foreach ($this->productVariantPrices as $productVariantPrice) {
            $clonedProductVariantPrice = clone $productVariantPrice;
            $clonedProductVariantPrice->setCurrency($this->defaultConversionRate);
            if ($this->freeFromPriceIncludesVat){
                $clonedProductVariantPrice->setVatCalculationType(VatCalculationType::WithVAT);
            }else{
                $clonedProductVariantPrice->setVatCalculationType(VatCalculationType::WithoutVAT);
            }
            $purchasePrice += $clonedProductVariantPrice->getPrice(true);
        }

        if ($this->additionalPurchaseCostFreezePolicy->isFrozen($this->purchase)) {
            $this->additionalPurchaseCosts = $this->purchase->getAdditionalPurchaseCosts()->toArray();
        }else{
            $this->additionalPurchaseCosts = iterator_to_array($this->additionalPurchaseCostProvider->get($this->purchase));
        }

        if ($this->purchase->getTransportation()) {
            $this->setTransportationPrice($purchasePrice, $this->purchase->getTransportation());
        }

        if ($this->purchase->getPaymentType()) {
            $this->setPaymentPrice($purchasePrice, $this->purchase->getPaymentType());
        }

        $this->setAdditionalPurchaseCostPrice($purchasePrice);

    }

    private function setAdditionalPurchaseCostPrice(float $purchasePrice): void
    {
        $this->additionalPurchasePriceCombined = null;
        $this->additionalPurchaseCostsCalculated = [];
        $this->additionalPurchaseCostPrices = [];
        foreach ($this->additionalPurchaseCosts as $additionalPurchaseCost){
            $includeFree = true;
            if ($additionalPurchaseCost instanceof AdditionalPurchaseCostInterface){
                $includeFree = $additionalPurchaseCost->includeFree();
                $additionalPurchaseCost = $additionalPurchaseCost->getAdditionalPurchaseCost();
            }
            // an issued purchase keeps the price that was valid when it was issued
            $handlingPrice = $this->serviceCalculationUtils->getHandlingPriceForService(
                $additionalPurchaseCost,
                $this->purchase->getPricingDate(),
            );
            $price = $handlingPrice ? $this->serviceCalculationUtils->calculateServicePrice(
                $handlingPrice,
                $this->conversionRate,
                $this->vatCalculationType,
                $purchasePrice,
                true
            ) : 0.0;
            if ($price > 0 or $includeFree){
                $this->additionalPurchaseCostsCalculated [] = new AdditionalPurchaseCostCalculatedPrice(
                    $additionalPurchaseCost,
                    $this->priceUtils->convertCurrency($price, $this->conversionRate)
                );

                $this->additionalPurchasePriceCombined += $price;
                $this->additionalPurchaseCostPrices[] = ['vat' => $handlingPrice?->getVat(), 'price' => $price];
            }
        }
    }

    private function setPaymentPrice(float $purchasePrice, PaymentType $paymentType): void
    {
        $handlingPrice = $this->serviceCalculationUtils->getHandlingPriceForService($paymentType);
        if (!$handlingPrice){
            $this->paymentHandlingPrice = null;
            $this->paymentPrice = null;
            return;
        }
        $this->paymentHandlingPrice = $handlingPrice;
        $this->paymentPrice = $this->serviceCalculationUtils->calculateServicePrice(
            $handlingPrice,
            $this->conversionRate,
            $this->vatCalculationType,
            $purchasePrice,
            true
        );
    }

    private function setTransportationPrice(float $purchasePrice, Transportation $transportation): void
    {
        $handlingPrice = $this->serviceCalculationUtils->getHandlingPriceForService($transportation);
        if (!$handlingPrice){
            $this->transportationPrice = null;
            $this->transportationHandlingPrice = null;
            return;
        }
        $this->transportationHandlingPrice = $handlingPrice;
        $this->transportationPrice = $this->serviceCalculationUtils->calculateServicePrice(
            $handlingPrice,
            $this->conversionRate,
            $this->vatCalculationType,
            $purchasePrice,
            true
        );
    }

    private function applyVoucher(?float $price): ?float
    {
        if ($this->vouchersValue === 0 or $this->voucherCalculationType === VoucherCalculationType::WithoutVoucher) {
            return $price;
        }
        $priceAppliedVoucher = $price - $this->vouchersValue;
        if ($this->voucherCalculationType === VoucherCalculationType::WithVoucherToMinus) {
            return $priceAppliedVoucher;
        }
        return max($priceAppliedVoucher, 0);
    }

    private function calculateVouchersValue(): void
    {
        $finalVouchersValue = 0;
        foreach ($this->vouchersUsed as $voucher) {
            assert($voucher instanceof Voucher);
            $finalVouchersValue += $voucher->getAmount();
        }
        $this->vouchersValue = $finalVouchersValue;
    }

    private function loadDiscountValue(): void
    {
        $variantDiscountSum = 0;
        foreach ($this->productVariantPrices as $productVariantPrice) {
            $variantDiscountSum += $productVariantPrice->getDiscountValue();
        }
        $this->discountValue = $variantDiscountSum;
    }

    private function loadDiscountPercentage(): void
    {
        $discountPercentageSum = 0;
        $discountPercentageCount = 0;
        foreach ($this->productVariantPrices as $productVariantPrice) {
            $discountPercentageSum += $productVariantPrice->getDiscountPercentage();
            $discountPercentageCount++;
        }

        $this->discountPercentage = $discountPercentageCount > 0 ? $discountPercentageSum / $discountPercentageCount : 0;
    }

}

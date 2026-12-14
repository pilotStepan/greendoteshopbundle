<?php

namespace Greendot\EshopBundle\Tests\Service\Price;

use Greendot\EshopBundle\Entity\Project\AdditionalPurchaseCost;
use Greendot\EshopBundle\Entity\Project\ConversionRate;
use Greendot\EshopBundle\Entity\Project\Currency;
use Greendot\EshopBundle\Entity\Project\HandlingPrice;
use Greendot\EshopBundle\Entity\Project\PaymentType;
use Greendot\EshopBundle\Entity\Project\Price;
use Greendot\EshopBundle\Entity\Project\Transportation;
use Greendot\EshopBundle\Entity\Project\Voucher;

class PriceCalculationFactoryUtil
{
    public static function makePrice(
        float  $unitPrice,
        float  $vatPercentage,
        ?int   $minimalAmount = null,
        ?float $discount = null,
        ?float $minPrice = null,
        ?bool  $isPackage = null,
    ): Price
    {
        return (new Price())
            ->setPrice($unitPrice)
            ->setVat((int) $vatPercentage)
            ->setMinimalAmount($minimalAmount ?? 1)
            ->setDiscount($discount ?? 0.0)
            ->setMinPrice($minPrice ?? 0.0)
            ->setIsPackage($isPackage ?? false)
            ->setValidFrom(new \DateTime('-1 day'))
            ->setValidUntil(new \DateTime('+1 day'));
    }

    public static function makeTransportation(
        float  $price,
        float  $vatPercentage,
        ?float $freeFromPrice,
        ?float $discount = 0.0,
    ): Transportation
    {
        return (new Transportation())
            ->addHandlingPrice(
                self::makeHandlingPrice(
                    $price,
                    $vatPercentage,
                    $freeFromPrice,
                    $discount
                )
            );
    }

    public static function makePaymentType(
        float  $price,
        float  $vatPercentage,
        ?float $freeFromPrice,
        ?float $discount = 0.0,
    ): PaymentType
    {
        return (new PaymentType())
            ->addHandlingPrice(
                self::makeHandlingPrice(
                    $price,
                    $vatPercentage,
                    $freeFromPrice,
                    $discount
                )
            );
    }

    public static function makeAdditionalPurchaseCost(int $id, float $price, float $vatPercentage): AdditionalPurchaseCost
    {
        $cost = (new AdditionalPurchaseCost())
            ->setName('Cost ' . $id)
            ->addHandlingPrice(self::makeHandlingPrice($price, $vatPercentage));
        // the calculated-price DTO is keyed by id, which only a persisted cost has
        (new \ReflectionProperty($cost, 'id'))->setValue($cost, $id);

        return $cost;
    }

    public static function czk(): Currency
    {
        // for testing purposes, rounding = 1
        $conversionRate = (new ConversionRate())
            ->setRate(1)
            ->setValidFrom(new \DateTime('-1 day'))
            ->setCreated(new \DateTime('-1 day'));

        return (new Currency())
            ->setName('CZK')
            ->addConversionRate($conversionRate)
            ->setRounding(1)
            ->setIsDefault(true);
    }

    public static function czkThreeSpaceRounding(): Currency
    {

        $conversionRate = (new ConversionRate())
            ->setRate(1)
            ->setValidFrom(new \DateTime('-1 day'))
            ->setCreated(new \DateTime('-1 day'));

        // for testing purposes, rounding = 1
        return (new Currency())
            ->setName('CZK')
            ->addConversionRate($conversionRate)
            ->setRounding(3)
            ->setIsDefault(true);
    }

    public static function eur(): Currency
    {
        $conversionRate = (new ConversionRate())
            ->setRate(0.04)
            ->setValidFrom(new \DateTime('-1 day'))
            ->setCreated(new \DateTime('-1 day'));
        // for testing purposes, rounding = 2
        return (new Currency())
            ->setName('EUR')
            ->addConversionRate($conversionRate)
            ->setRounding(2)
            ->setIsDefault(false);
    }

    private static function makeHandlingPrice(
        float                      $price,
        float                      $vat,
        float                      $freeFromPrice = INF,
        float                      $discount = 0.0,
    ): HandlingPrice
    {
        return (new HandlingPrice())
            ->setPrice($price)
            ->setVat((int) $vat)
            ->setFreeFromPrice($freeFromPrice)
            ->setDiscount($discount)
            ->setValidFrom(new \DateTime('-1 day'))
            ->setValidUntil(new \DateTime('+1 day'))
        ;
    }

    public static function makeVoucher(int $amount): Voucher
    {
        return (new Voucher())
            ->setAmount($amount)
        ;
    }
}
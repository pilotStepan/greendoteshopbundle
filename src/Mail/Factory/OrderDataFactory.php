<?php
declare(strict_types=1);

namespace Greendot\EshopBundle\Mail\Factory;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;
use RuntimeException;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use Greendot\EshopBundle\Utils\PriceHelper;
use Greendot\EshopBundle\Mail\Data\OrderData;
use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\Entity\Project\Currency;
use Greendot\EshopBundle\Mail\Data\OrderItemData;
use Greendot\EshopBundle\Service\QRcodeGenerator;
use Greendot\EshopBundle\Enum\VatCalculationType;
use Greendot\EshopBundle\Url\PurchaseUrlGenerator;
use Greendot\EshopBundle\Mail\Data\OrderAddressData;
use Greendot\EshopBundle\Mail\Data\OrderPaymentData;
use Greendot\EshopBundle\Service\Price\PurchasePrice;
use Greendot\EshopBundle\Enum\PaymentTypeActionGroup;
use Greendot\EshopBundle\Mail\Data\OrderTransportationData;
use Greendot\EshopBundle\Entity\Project\PurchaseDiscussion;
use Greendot\EshopBundle\Money\Money;
use Greendot\EshopBundle\Service\CurrencyManager;
use Greendot\EshopBundle\Service\Price\PurchasePriceFactory;
use Greendot\EshopBundle\Repository\Project\CurrencyRepository;
use Greendot\EshopBundle\Service\Price\ProductVariantPriceFactory;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Factory to create OrderData for email notifications.
 *
 * This factory builds the data structure needed for order emails, including
 * items, transportation, payment details, and addresses.
 */
class OrderDataFactory
{
    private PurchasePrice $purchasePrice;

    public function __construct(
        private PurchasePriceFactory       $purchasePriceFactory,
        private ProductVariantPriceFactory $productVariantPriceFactory,
        private CurrencyRepository         $currencyRepository,
        private CurrencyManager            $currencyManager,
        private QRcodeGenerator            $qrGenerator,
        private PurchaseUrlGenerator       $purchaseUrlGenerator,
        private readonly LoggerInterface   $logger,
        private readonly TranslatorInterface $translator,
        #[Autowire(param: 'greendot_eshop.shop.secondary_currency_name')]
        private string $secondaryCurrencyName,
    ) {}

    public function create(Purchase $purchase): OrderData
    {
        [$czk, $eur] = $this->loadCurrencies();
        $vatCalculation = $purchase->isVatExempted() ? VatCalculationType::WithoutVAT : VatCalculationType::WithVAT;
        $this->purchasePrice = $this->purchasePriceFactory->create($purchase, $czk, $vatCalculation);

        $moneyPrimary = $this->currencyManager->getForPurchase($purchase);
        $moneySecondary = $this->currencyManager->getSecondaryFor($moneyPrimary);

        $qr = $this->buildQrCode($purchase);
        $payLink = $this->buildPayLink($purchase);
        $items = $this->buildItems($purchase, $czk, $vatCalculation);
        $transportation = $this->buildTransportation($purchase, $czk, $eur, $moneyPrimary, $moneySecondary);
        $payment = $this->buildPayment($purchase, $czk, $eur, $moneyPrimary, $moneySecondary);
        $addresses = $this->buildAddresses($purchase);
        $purchaseNote = $this->extractNote($purchase);
        [$totalPriceCzk, $totalPriceEur] = array_values($this->buildTotalPrices($czk, $eur));
        $clientSectionUrl = $this->purchaseUrlGenerator->buildOrderDetailUrl($purchase);
        [$totalMoney, $totalPriceMoney, $totalMoneySecondary, $totalPriceMoneySecondary] =
            $this->buildTotalMoney($purchase, $vatCalculation, $moneySecondary);

        return new OrderData(
            purchaseId: $purchase->getId(),
            orderNumber: $purchase->getOrderNumber(),
            variableSymbol: $purchase->getOrderNumber() !== null ? (string) $purchase->getOrderNumber() : null,
            vatExempted: $purchase->isVatExempted(),
            qrCodeUri: $qr,
            payLink: $payLink,
            trackingUrl: $this->purchaseUrlGenerator->buildTrackingUrl($purchase),
            trackingNumber: $purchase->getTransportNumber(),
            purchaseNote: $purchaseNote,
            transportation: $transportation,
            payment: $payment,
            addresses: $addresses,
            items: $items,
            primaryCurrency: strtolower($czk->getIso()),
            orderPaid: $purchase->isPaid(),
            alreadyShipped: $purchase->hasAnyPlace('log_shipped', 'log_picked_up', 'log_delivered'),
            totalPriceCzk: $totalPriceCzk,
            totalPriceEur: $totalPriceEur,
            clientSectionUrl: $clientSectionUrl,
            totalMoney: $totalMoney,
            totalPriceMoney: $totalPriceMoney,
            totalMoneySecondary: $totalMoneySecondary,
            totalPriceMoneySecondary: $totalPriceMoneySecondary,
        );
    }

    /** @return array{Currency, Currency} */
    private function loadCurrencies(): array
    {
        $czk = $this->currencyRepository->findOneBy(['isDefault' => true]);
        $eur = $this->currencyRepository->findOneBy(['name' => $this->secondaryCurrencyName]);

        if (!$czk || !$eur) {
            throw new RuntimeException('Missing CZK or EUR currency in DB.');
        }

        return [$czk, $eur];
    }

    private function buildTotalMoney(Purchase $purchase, VatCalculationType $vatCalculation, Currency $moneySecondary): array
    {
        $currency = $this->currencyManager->getForPurchase($purchase);
        $calc = $this->purchasePriceFactory->create($purchase, $currency, $vatCalculation);

        $totalMoney = $calc->getMoney(true);
        $totalPriceMoney = PriceHelper::formatPrice($totalMoney->value, $currency);

        $calcSecondary = $this->purchasePriceFactory->create($purchase, $moneySecondary, $vatCalculation);
        $totalMoneySecondary = $calcSecondary->getMoney(true);
        $totalPriceMoneySecondary = PriceHelper::formatPrice($totalMoneySecondary->value, $moneySecondary);

        return [$totalMoney, $totalPriceMoney, $totalMoneySecondary, $totalPriceMoneySecondary];
    }

    private function buildQrCode(Purchase $purchase): ?string
    {
        // Don't build if cant be paid or already paid
        if (!$this->canBePaid($purchase) || $purchase->isPaid()) {
            return null;
        }

        try {
            return $this->qrGenerator->getFullUrl($purchase);
        } catch (Throwable $e) {
            $this->logger->error('Failed to generate QR code for purchase {purchaseId}', ['purchaseId' => $purchase->getId(), 'exception' => $e]);
            return null;
        }
    }

    private function buildPayLink(Purchase $purchase): ?string
    {
        if (!$this->canBePaid($purchase) || $purchase->isPaid()) {
            return null;
        }

        return $this->purchaseUrlGenerator->buildPayUrl($purchase);
    }

    /** @return OrderItemData[] */
    protected function buildItems(Purchase $purchase, Currency $currency, VatCalculationType $vatCalculation): array
    {
        $items = [];

        foreach ($purchase->getProductVariants() as $ppv) {
            $priceCalc = $this->productVariantPriceFactory->create($ppv, $currency, vatCalculationType: $vatCalculation);
            $variant = $ppv->getProductVariant();
            $product = $variant->getProduct();
            $unitPrice = $priceCalc->getPiecePrice() ?? 0.0;
            $totalPrice = $priceCalc->getPrice() ?? 0.0;

            $items[] = new OrderItemData(
                productId: $product->getId(),
                name: $variant->getName() ?? $product->getName(),
                productSlug: $product->getSlug(),
                quantity: $ppv->getAmount(),
                unitPrice: PriceHelper::formatPrice($unitPrice, $currency),
                totalPrice: PriceHelper::formatPrice($totalPrice, $currency),
                externalId: $product->getExternalId(),
            );
        }

        return $items;
    }

    private function buildTransportation(Purchase $purchase, Currency $czk, Currency $eur, Currency $moneyPrimary, Currency $moneySecondary): OrderTransportationData
    {
        $transportation = $purchase->getTransportation();

        $priceCzk = $this->purchasePrice->setCurrency($czk)->getTransportationPrice() ?? 0.0;
        $priceEur = $this->purchasePrice->setCurrency($eur)->getTransportationPrice() ?? 0.0;

        $pricePrimaryValue = $this->purchasePrice->setCurrency($moneyPrimary)->getTransportationPrice() ?? 0.0;
        $priceSecondaryValue = $this->purchasePrice->setCurrency($moneySecondary)->getTransportationPrice() ?? 0.0;
        $this->purchasePrice->setCurrency($czk);

        return new OrderTransportationData(
            action: $transportation->getTransportationAction()->value,
            country: $transportation->getCountry(),
            name: $transportation->getName(),
            description: $transportation->getDescription(),
            priceCzk: PriceHelper::formatPrice($priceCzk, $czk, freeLabel: $this->translator->trans('Bez poplatku')),
            priceEur: PriceHelper::formatPrice($priceEur, $eur, freeLabel: $this->translator->trans('Bez poplatku')),
            branchName: $purchase->getBranch()?->getName(),
            mailDescription: $transportation->getDescriptionMail(),
            priceMoneyPrimary: Money::fromCurrency($pricePrimaryValue, $moneyPrimary),
            pricePrimaryFormatted: PriceHelper::formatPrice($pricePrimaryValue, $moneyPrimary, freeLabel: $this->translator->trans('Bez poplatku')),
            priceMoneySecondary: Money::fromCurrency($priceSecondaryValue, $moneySecondary),
            priceSecondaryFormatted: PriceHelper::formatPrice($priceSecondaryValue, $moneySecondary, freeLabel: $this->translator->trans('Bez poplatku')),
        );
    }

    private function buildPayment(Purchase $purchase, Currency $czk, Currency $eur, Currency $moneyPrimary, Currency $moneySecondary): OrderPaymentData
    {
        $paymentType = $purchase->getPaymentType();

        $priceCzk = $this->purchasePrice->setCurrency($czk)->getPaymentPrice() ?? 0.0;
        $priceEur = $this->purchasePrice->setCurrency($eur)->getPaymentPrice() ?? 0.0;

        $pricePrimaryValue = $this->purchasePrice->setCurrency($moneyPrimary)->getPaymentPrice() ?? 0.0;
        $priceSecondaryValue = $this->purchasePrice->setCurrency($moneySecondary)->getPaymentPrice() ?? 0.0;
        $this->purchasePrice->setCurrency($czk);

        return new OrderPaymentData(
            action: $paymentType->getActionGroup()->value,
            country: $paymentType->getCountry(),
            name: $paymentType->getName(),
            description: $paymentType->getDescription(),
            mailDescription: $paymentType->getDescritionMail(),
            priceCzk: PriceHelper::formatPrice($priceCzk, $czk, freeLabel: $this->translator->trans('Bez poplatku')),
            priceEur: PriceHelper::formatPrice($priceEur, $eur, freeLabel: $this->translator->trans('Bez poplatku')),
            bankNumber: $paymentType->getBankNumber(),
            bankAccount: $paymentType->getAccount(),
            bankName: $paymentType->getBankName(),
            bankIban: $paymentType->getIban(),
            priceMoneyPrimary: Money::fromCurrency($pricePrimaryValue, $moneyPrimary),
            pricePrimaryFormatted: PriceHelper::formatPrice($pricePrimaryValue, $moneyPrimary, freeLabel: $this->translator->trans('Bez poplatku')),
            priceMoneySecondary: Money::fromCurrency($priceSecondaryValue, $moneySecondary),
            priceSecondaryFormatted: PriceHelper::formatPrice($priceSecondaryValue, $moneySecondary, freeLabel: $this->translator->trans('Bez poplatku')),
        );
    }

    /** @return array{billing: OrderAddressData, shipping: ?OrderAddressData} */
    private function buildAddresses(Purchase $purchase): array
    {
        $addr = $purchase->getPurchaseAddress();

        $billing = new OrderAddressData(
            fullName: $purchase->getClient()->getFullname(),
            street: $addr->getStreet(),
            city: $addr->getCity(),
            zip: $addr->getZip(),
            company: $addr->getCompany(),
            ic: $addr->getIc(),
            dic: $addr->getDic(),
        );

        $shipping = null;
        if ($addr->getShipStreet() && $addr->getShipCity() && $addr->getShipZip()) {
            $shipping = new OrderAddressData(
                fullName: trim(($addr->getShipName() ?? '') . ' ' . ($addr->getShipSurname() ?? '')),
                street: $addr->getShipStreet(),
                city: $addr->getShipCity(),
                zip: $addr->getShipZip(),
                company: $addr->getShipCompany(),
                ic: $addr->getShipIc(),
                dic: $addr->getShipDic(),
            );
        }

        return [
            'billing' => $billing,
            'shipping' => $shipping,
        ];
    }

    private function extractNote(Purchase $purchase): ?string
    {
        /* @var $discussion PurchaseDiscussion|null */
        $discussion = $purchase->getPurchaseDiscussions()->first();
        return ($discussion && !$discussion->getIsAdmin())
            ? $discussion->getContent()
            : null;
    }

    /* @return string[] */
    private function buildTotalPrices(Currency ...$currencies): array
    {
        $totals = [];
        foreach ($currencies as $currency) {
            $this->purchasePrice->setCurrency($currency);
            $price = $this->purchasePrice->getPrice(true) ?? 0.0;
            $totals[] = PriceHelper::formatPrice($price, $currency);
        }
        return $totals;
    }

    private function canBePaid(Purchase $purchase): bool
    {
        if ($purchase->isPaid()) {
            return false;
        }

        // Don't allow to pay if cash on delivery
        $actionGroup = $purchase->getPaymentType()->getActionGroup();
        return $actionGroup !== PaymentTypeActionGroup::ON_DELIVERY;
    }
}
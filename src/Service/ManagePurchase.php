<?php


namespace Greendot\EshopBundle\Service;


use DateTime;
use Exception;
use RuntimeException;
use InvalidArgumentException;
use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\Money\Exception\PurchaseCurrencyMismatchException;
use Greendot\EshopBundle\Service\Vies\ManageVies;
use Greendot\EshopBundle\Enum\VatCalculationType;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Greendot\EshopBundle\Entity\Project\PaymentType;
use Greendot\EshopBundle\Parcel\ParcelServiceProviderInterface;
use Greendot\EshopBundle\Parcel\Exception\ParcelServiceNotFoundException;
use Greendot\EshopBundle\Entity\Project\ProductVariant;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Greendot\EshopBundle\Parcel\Message\CreateParcelMessage;
use Greendot\EshopBundle\Service\Price\PurchasePriceFactory;
use Greendot\EshopBundle\Entity\Project\PurchaseProductVariant;
use Greendot\EshopBundle\Repository\Project\PurchaseRepository;
use Greendot\EshopBundle\Workflow\PurchaseWorkflowContract as PWC;
use Greendot\EshopBundle\Service\Price\ProductVariantPriceFactory;

readonly class ManagePurchase
{
    public function __construct(
        private CurrencyManager                $currencyManager,
        private PurchasePriceFactory           $purchasePriceFactory,
        private ProductVariantPriceFactory     $productVariantPriceFactory,
        private PurchaseRepository             $purchaseRepository,
        private ManageVies                     $manageVies,
        private MessageBusInterface            $bus,
        private ParcelServiceProviderInterface $parcelServiceProvider,
        #[Target(PWC::NAME->value)]
        private WorkflowInterface              $purchaseFlow,
    ) {}

    public function addProductVariantToPurchase(Purchase $purchase, ProductVariant $productVariant, $amount = 1): Purchase
    {
        $purchaseProductVariants = $purchase->getProductVariants();
        $hasProductVariant = false;
        foreach ($purchaseProductVariants as $purchaseProductVariant) {
            $variant = $purchaseProductVariant->getProductVariant();
            if ($variant->getId() === $productVariant->getId()) {
                $hasProductVariant = true;
                $purchaseProductVariant->setAmount($purchaseProductVariant->getAmount() + $amount);
                break;
            }
        }

        if (!$hasProductVariant) {
            $purchaseProductVariant = new PurchaseProductVariant();
            $purchaseProductVariant->setProductVariant($productVariant);
            $purchaseProductVariant->setAmount($amount);
            $purchase->addProductVariant($purchaseProductVariant);
        }
        return $purchase;
    }

    public function ensureCurrency(Purchase $purchase): void
    {
        $paymentTypeCurrency = $purchase->getPaymentType()?->getCurrency();

        if ($purchase->getCurrency() === null) {
            $purchase->setCurrency($paymentTypeCurrency ?? $this->currencyManager->get());
            return;
        }

        if ($paymentTypeCurrency !== null && $paymentTypeCurrency !== $purchase->getCurrency()) {
            throw PurchaseCurrencyMismatchException::forPurchase($purchase);
        }
    }

    public function generateInquiryNumber(Purchase $purchase): string
    {
        return sprintf('%010d%s', $purchase->getDateCreated()->getTimestamp(), $purchase->getId());
    }

    public function findPurchaseByInquiryNumber(string $inquiryNumber): Purchase
    {
        // The inquiry number is expected to be at least 11 characters (10 for timestamp, then the purchase ID)
        if (strlen($inquiryNumber) <= 10) {
            throw new InvalidArgumentException("Inquiry ID has a wrong format.");
        }

        // Extract the purchase ID (after the first 10 characters)
        $purchaseId = substr($inquiryNumber, 10);
        $purchase = $this->purchaseRepository->find($purchaseId);
        if (!$purchase) {
            throw new RuntimeException("Purchase not found for inquiry number: $inquiryNumber.");
        }
        return $purchase;
    }

    public function generateTransportData(Purchase $purchase): void
    {
        // dispatch only if corresponding parcel service exists
        try {
            $this->parcelServiceProvider->getByPurchase($purchase);
        } catch (ParcelServiceNotFoundException) {
            return;
        }

        $this->bus->dispatch(
            new CreateParcelMessage($purchase->getId()),
        );
    }

    /**
     * @throws \Throwable
     */
    public function applyBankTransferPayment(Purchase $purchase, PaymentType $paymentType, array $context = []): void
    {
        if ($purchase->isPaid()) {
            return;
        }

        $this->purchaseFlow->apply($purchase, PWC::T_PAY_PAY->value, $context);
        $purchase->setPaymentType($paymentType);
    }

    /**
     * @return bool true when the purchase was settled by this call (false also for an already-paid one)
     */
    public function settleIfNothingToPay(Purchase $purchase, array $context = []): bool
    {
        $this->preparePrices($purchase);
        $total = $purchase->getTotalMoney();

        if ($total->isPositive() || !$this->purchaseFlow->can($purchase, PWC::T_PAY_PAY->value)) {
            return false;
        }

        $this->purchaseFlow->apply($purchase, PWC::T_PAY_PAY->value, [
            'amount' => $total->value,
            'currency' => $total->iso,
            ...$context,
        ]);

        return true;
    }

    // Don't delete, used from consumer app
    public function issueInvoice(Purchase $purchase): void
    {
        if ($purchase->getInvoiceNumber() !== null) {
            return;
        }

        $invoiceNumber = $this->purchaseRepository->findNextInvoiceNumber();
        $purchase->setInvoiceNumber($invoiceNumber);
        $purchase->setDateInvoiced(new DateTime());
    }

    public function isPurchaseValid(Purchase $purchase): bool
    {
        $purchaseProductVariants = $purchase->getProductVariants();

        foreach ($purchaseProductVariants as $purchaseProductVariant) {
            $productVariant = $purchaseProductVariant->getProductVariant();
            if (!$purchaseProductVariant->isAvailable() || $productVariant->getAvailability()->getId() !== 1) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param Purchase $purchase
     * @return void
     * @throws Exception
     */
    public function processVatNumber(Purchase $purchase): void
    {
        $vatNumber = $purchase->getPurchaseAddress()->getDic();
        if (!$vatNumber || stripos($vatNumber, 'CZ') === 0) return;


        $vatInfo = $this->manageVies->getVatInfo($vatNumber);

        if (!$vatInfo->isValid) {
            throw new InvalidArgumentException("Dané DIČ není platné.");
        }

        if ($vatInfo->isVatExempted) {
            $purchase->setIsVatExempted(true);
            // Recalculate prices if VAT exemption has changed
            $this->preparePrices($purchase);
        }
    }

    // sets required price data for pased Purchase entity
    public function preparePrices(Purchase $purchase): Purchase
    {
        $currency = $this->currencyManager->get();
        $purchaseCurrency = $this->currencyManager->getForPurchase($purchase);

        $purchasePriceCalc = $this->purchasePriceFactory->create(
            $purchase,
            $currency,
            VatCalculationType::WithVAT,
        );

        $purchase->setTotalPrice(
            $purchasePriceCalc->getPrice(true),
        );
        $purchase->setTotalPriceNoServices(
            $purchasePriceCalc->getPrice(false),
        );

        if ($purchase->getTransportation()) {
            $purchase->setTransportationPrice(
                $purchasePriceCalc->getTransportationPrice(),
            );
        }
        if ($purchase->getPaymentType()) {
            $purchase->setPaymentPrice(
                $purchasePriceCalc->getPaymentPrice(),
            );
        }

        if ($purchaseCurrency !== $currency) {
            $purchasePriceCalc->setCurrency($purchaseCurrency);
        }
        $purchase->setTotalMoney($purchasePriceCalc->getMoney(true));
        $purchase->setTotalMoneyNoServices($purchasePriceCalc->getMoney(false));
        if ($purchase->getTransportation()) {
            $purchase->setTransportationMoney($purchasePriceCalc->getTransportationMoney());
        }
        if ($purchase->getPaymentType()) {
            $purchase->setPaymentMoney($purchasePriceCalc->getPaymentMoney());
        }

        foreach ($purchase->getProductVariants() as $productVariant) {
            $productVariantPriceCalc = $this->productVariantPriceFactory->create(
                $productVariant,
                $currency,
                vatCalculationType: VatCalculationType::WithVAT,
            );
            $productVariant->setTotalPrice(
                $productVariantPriceCalc->getPrice(),
            );
            if ($purchaseCurrency !== $currency) {
                $productVariantPriceCalc->setCurrency($purchaseCurrency);
            }
            $productVariant->setTotalMoney($productVariantPriceCalc->getMoney());
        }

        return $purchase;
    }
}
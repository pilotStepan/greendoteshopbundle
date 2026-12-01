<?php

namespace Greendot\EshopBundle\Controller\Shop;

use Psr\Log\LoggerInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Workflow\Registry;
use Knp\Component\Pager\PaginatorInterface;
use Greendot\EshopBundle\Form\ClientFormType;
use Symfony\Component\HttpFoundation\Request;
use Greendot\EshopBundle\Service\InvoiceMaker;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Greendot\EshopBundle\Entity\Project\Voucher;
use Greendot\EshopBundle\Form\ClientAddressType;
use Greendot\EshopBundle\Service\ManagePurchase;
use Greendot\EshopBundle\Service\CurrencyManager;
use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\Enum\VatCalculationType;
use Greendot\EshopBundle\Service\PriceCalculator;
use Greendot\EshopBundle\Service\QRcodeGenerator;
use Greendot\EshopBundle\Service\CertificateMaker;
use Symfony\Component\HttpFoundation\JsonResponse;
use Greendot\EshopBundle\Url\PurchaseUrlGenerator;
use Greendot\EshopBundle\Attribute\DisableListeners;
use Greendot\EshopBundle\Enum\VoucherCalculationType;
use Greendot\EshopBundle\Attribute\CustomApiEndpoint;
use Greendot\EshopBundle\Entity\Project\ClientAddress;
use Greendot\EshopBundle\Enum\DiscountCalculationType;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Greendot\EshopBundle\Form\ClientChangePasswordFormType;
use Greendot\EshopBundle\Service\Price\PurchasePriceFactory;
use Greendot\EshopBundle\Repository\Project\ClientRepository;
use Greendot\EshopBundle\Repository\Project\VoucherRepository;
use Greendot\EshopBundle\Entity\Project\PurchaseProductVariant;
use Greendot\EshopBundle\Repository\Project\PurchaseRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Filesystem\Exception\FileNotFoundException;
use Greendot\EshopBundle\Service\Price\ProductVariantPriceFactory;
use Greendot\EshopBundle\Controller\TurnOffIsActiveFilterController;
use Greendot\EshopBundle\Repository\Project\ProductVariantRepository;
use Greendot\EshopBundle\EventSubscriber\AnonymousClientLogoutListener;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class ClientSectionController extends AbstractController implements TurnOffIsActiveFilterController
{
    private const ARES_ENDPOINT = "https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/ekonomicke-subjekty/";

    #[DisableListeners([
        AnonymousClientLogoutListener::class,
    ])]
    #[Route('/client/download-invoice/{orderId}', name: 'client_download_invoice')]
    public function downloadInvoice(
        int                    $orderId,
        InvoiceMaker           $invoiceMaker,
        EntityManagerInterface $entityManager,
        LoggerInterface        $logger,
    ): Response
    {
        $purchaseRepository = $entityManager->getRepository(Purchase::class);
        $purchase = $purchaseRepository->find($orderId);

        $this->denyAccessUnlessGranted('view', $purchase);

        try {
            $pdfFilePath = $invoiceMaker->createInvoiceOrProforma($purchase);

            if (!file_exists($pdfFilePath)) {
                throw new FileNotFoundException($pdfFilePath);
            }

            $response = new BinaryFileResponse($pdfFilePath);
            $response->setContentDisposition(
                ResponseHeaderBag::DISPOSITION_ATTACHMENT,
                'faktura-' . $purchase->getOrderNumber() . '.pdf',
            );

            return $response;
        } catch (\Exception $e) {
            $logger->error('Invoice download failed', [
                'orderId' => $orderId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return $this->render('error/invoice-error.html.twig', [
                'orderId' => $orderId,
                'errorMessage' => $e->getMessage(),
            ], new Response('', Response::HTTP_NOT_FOUND));
        }
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/zakaznik', name: 'client_section_index', options: ['expose' => true], priority: 2)]
    public function index(
        ClientRepository   $clientRepository,
        PurchaseRepository $purchaseRepository,
        ManagePurchase     $managePurchase,
    ): Response
    {
        $client = $clientRepository->find($this->getUser());
        $lastOrder = $purchaseRepository->lastPurchaseOfUser($client);

        if ($lastOrder) {
            $managePurchase->preparePrices($lastOrder);
        }

        return $this->render('client-section/index.html.twig', [
            'client' => $client,
            'lastOrder' => $lastOrder,
        ]);
    }

    #[DisableListeners([
        AnonymousClientLogoutListener::class,
    ])]
    #[Route('/zakaznik/platba/{purchaseID}', name: 'client_section_payment')]
    public function payment(
        int                  $purchaseID,
        PurchaseRepository   $purchaseRepository,
        QRcodeGenerator      $qrCodeGenerator,
        PriceCalculator      $priceCalculator,
        PurchasePriceFactory $purchasePriceFactory,
        ClientRepository     $clientRepository,
        CurrencyManager      $currencyManager,
    ): Response
    {
        $client = $clientRepository->find($this->getUser());

        $purchase = $purchaseRepository->find($purchaseID);
        $currency = $currencyManager->get();

        $this->denyAccessUnlessGranted('view', $purchase);


        $totalPrice = $priceCalculator->calculatePurchasePrice(
            $purchase,
            $currency,
            1,
            true,
            VatCalculationType::WithVAT,
            DiscountCalculationType::WithDiscount,
            VoucherCalculationType::WithoutVoucher,
            true,
        );

        $purchaseCurrency = $currencyManager->getForPurchase($purchase);
        $totalMoney = $purchasePriceFactory
            ->create($purchase, $purchaseCurrency, VatCalculationType::WithVAT, DiscountCalculationType::WithDiscount, VoucherCalculationType::WithoutVoucher)
            ->getMoney(true);

        $qrCodePath = $qrCodeGenerator->getUri($purchase);

        return $this->render('client-section/payment.html.twig', [
            'client' => $client,
            'purchase' => $purchase,
            'QRcode' => $qrCodePath,
            'totalPrice' => $totalPrice,
            'totalMoney' => $totalMoney,
            'currencySymbol' => $currency->getSymbol(),
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/zakaznik/objednavky', name: 'client_section_orders', options: ['expose' => true])]
    public function orders(
        ClientRepository   $clientRepository,
        PurchaseRepository $orderRepository,
        PaginatorInterface $paginator,
        Request            $request,
        ManagePurchase     $managePurchase,
    ): Response
    {
        $client = $clientRepository->find($this->getUser());
        $orders = $orderRepository->getClientPurchases($client);
        $carts = $orderRepository->getClientCarts($client);
        $pagination = $paginator->paginate($orders, $request->query->getInt('page', 1), 5);
        $pagination->setTemplate('pagination/pagination.html.twig');

        foreach ($pagination as $purchase) {
            $managePurchase->preparePrices($purchase);
        }
        foreach ($carts as $cart) {
            $managePurchase->preparePrices($cart);
        }

        return $this->render('client-section/orders.html.twig', [
            'client' => $client,
            'orders' => $orders,
            'drafts' => $carts,
            'pagination' => $pagination,
        ]);
    }

    #[DisableListeners([AnonymousClientLogoutListener::class])]
    #[Route('/zakaznik/objednavka/{id}', name: 'client_section_order_detail')]
    public function order(
        int                        $id,
        PurchaseRepository         $purchaseRepository,
        QRcodeGenerator            $qrCodeGenerator,
        PurchasePriceFactory       $purchasePriceFactory,
        ProductVariantPriceFactory $productVariantPriceFactory,
        ManagePurchase             $managePurchase,
        Request                    $request,
        PurchaseUrlGenerator       $purchaseUrlGenerator,
        ClientRepository           $clientRepository,
        CurrencyManager            $currencyManager,
    ): Response
    {
        $purchase = $purchaseRepository->find($id);

        $this->denyAccessUnlessGranted('view', $purchase);

        $currency = $currencyManager->get();

        $created = $request->query->get('created');

        $priceCalculator = $purchasePriceFactory->create($purchase, $currency);

        $purchaseCurrency = $currencyManager->getForPurchase($purchase);
        $purchaseMoneyCalculator = $purchasePriceFactory->create($purchase, $purchaseCurrency);

        $managePurchase->preparePrices($purchase);

        $qrCodePath = $qrCodeGenerator->getUri($purchase);

        $paylink = $purchaseUrlGenerator->buildPayUrl($purchase);
        $trackingUrl = $purchaseUrlGenerator->buildTrackingUrl($purchase);

        $client = $clientRepository->find($this->getUser());

        return $this->render('client-section/order-detail.html.twig', [
            'client' => $client,
            'purchase' => $purchase,
            'QRcode' => $qrCodePath,
            'priceCalculator' => $priceCalculator,
            'purchaseMoneyCalculator' => $purchaseMoneyCalculator,
            'productPriceCalculator' => $productVariantPriceFactory,
            'currency' => $currency,
            'purchaseCurrency' => $purchaseCurrency,
            'created' => $created,
            'payLink' => $paylink,
            'trackingUrl' => $trackingUrl,
        ]);
    }

    /** @deprecated old route, merged with client_section_orders */
    #[IsGranted('ROLE_USER')]
    #[Route('/zakaznik/nedokoncene-objednavky', name: 'client_section_draft_orders')]
    public function draftOrders(
        ClientRepository   $clientRepository,
        PurchaseRepository $orderRepository,
        PaginatorInterface $paginator,
        Request            $request,
        ManagePurchase     $managePurchase,
    ): Response
    {
        if (!$user = $this->getUser()) return $this->redirectToRoute('web_homepage');
        if (!$client = $clientRepository->find($user)) return $this->redirectToRoute('web_homepage');

        $orders = $orderRepository->getClientCarts($client);

        $pagination = $paginator->paginate($orders, $request->query->getInt('page', 1), 5);
        $pagination->setTemplate('pagination/pagination.html.twig');

        foreach ($pagination as $purchase) {
            $managePurchase->preparePrices($purchase);
        }

        return $this->render('client-section/draft-orders.html.twig', [
            'client' => $client,
            'orders' => $orders,
            'pagination' => $pagination,
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/zakaznik/zmena-udaju', name: 'client_section_personal', options: ['expose' => true])]
    public function profileDataChange(
        Request                $request,
        ClientRepository       $clientRepository,
        EntityManagerInterface $entityManager,
    ): Response
    {
        if (!$user = $this->getUser()) return $this->redirectToRoute('web_homepage');
        if (!$client = $clientRepository->find($user)) return $this->redirectToRoute('web_homepage');

        $lastAddress = $client->getClientAddresses()->last() ?: new ClientAddress();

        $form = $this->createForm(ClientFormType::class, $client);
        $addressForm = $this->createForm(ClientAddressType::class, $lastAddress);

        $form->handleRequest($request);
        $addressForm->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $addressForm->isSubmitted() && $addressForm->isValid()) {
            $entityManager->persist($client);

            if (!$lastAddress->getId()) {
                $lastAddress->setClient($client);
                $client->addClientAddress($lastAddress);
            }
            $lastAddress->setIsPrimary(true);
            $entityManager->persist($lastAddress);

            $entityManager->flush();

            $this->addFlash('success', 'Your profile has been updated.');
            return $this->redirectToRoute('client_section_personal');
        }

        return $this->render('client-section/personal.html.twig', [
            'form' => $form->createView(),
            'addressForm' => $addressForm->createView(),
            'client' => $client,
            'address' => $lastAddress,
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/zakaznik/nastaveni', name: 'client_section_settings')]
    public function settings(
        Request                     $request,
        UserPasswordHasherInterface $passwordHasher,
        EntityManagerInterface      $entityManager,
        ClientRepository            $clientRepository): Response
    {
        $client = $clientRepository->find($this->getUser());

        $form = $this->createForm(ClientChangePasswordFormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $currentPassword = $form->get('currentPassword')->getData();

            if ($passwordHasher->isPasswordValid($client, $currentPassword)) {
                $newPassword = $form->get('newPassword')->getData();
                $client->setPassword($passwordHasher->hashPassword($client, $newPassword));

                $entityManager->persist($client);
                $entityManager->flush();

                $this->addFlash('success', 'Vaše heslo bylo úspěšně změněno.');

                return $this->redirectToRoute('client_section_settings');
            } else {
                $this->addFlash('error', 'Současné heslo není správné.');
            }
        }

        return $this->render('client-section/settings.html.twig', [
            'form' => $form->createView(),
            'client' => $client,
        ]);
    }

    #[CustomApiEndpoint]
    #[Route('/api/calculate-purchase/{purchaseID}', name: 'api_calculate_purchase')]
    public function calculatePurchase(
        int                $purchaseID,
        PriceCalculator    $priceCalculator,
        PurchaseRepository $purchaseRepository,
        CurrencyManager    $currencyManager,
    ): JsonResponse
    {
        $purchase = $purchaseRepository->find($purchaseID);
        $currency = $currencyManager->get();

        $purchasePrice = $priceCalculator->calculatePurchasePrice(
            $purchase,
            $currency,
            1,
            true,
            VatCalculationType::WithVAT,
            DiscountCalculationType::WithDiscount,
            VoucherCalculationType::WithoutVoucher,
            true,
        );

        $purchasePrice = (string)$purchasePrice . ' ' . $currency->getSymbol();

        return new JsonResponse(['purchasePrice' => $purchasePrice], 200);
    }

    #[CustomApiEndpoint]
    #[Route('/api/calculate-variant/{variantID}/{amount}', name: 'api_calculate_variant')]
    public function calculateVariant(
        int                      $variantID,
        int                      $amount,
        PriceCalculator          $priceCalculator,
        ProductVariantRepository $repository,
        CurrencyManager          $currencyManager,
    ): JsonResponse
    {
        $productVariant = $repository->find($variantID);
        $purchaseProductVariant = new PurchaseProductVariant();
        $purchase = new Purchase();

        $purchaseProductVariant->setProductVariant($productVariant);
        $purchaseProductVariant->setAmount($amount);
        $purchaseProductVariant->setPurchase($purchase);

        $currency = $currencyManager->get();

        $productVariantPrice = $priceCalculator->calculateProductVariantPrice(
            $purchaseProductVariant,
            $currency,
            VatCalculationType::WithVAT,
            DiscountCalculationType::WithDiscount,
            false,
            true,
        );

        if ($currency->getId() === 1) {
            $numericPrice = str_replace(',', '.', $productVariantPrice);
            $productVariantPrice = round((float)$numericPrice);
        }

        $productVariantPrice = (string)$productVariantPrice . ' ' . $currency->getSymbol();

        return new JsonResponse([
            'variantPrice' => $productVariantPrice,
        ], 200);
    }

    #[CustomApiEndpoint]
    #[Route('/api/ares-{ico}', name: 'ares_api')]
    public function aresTest($ico, TranslatorInterface $translator): JsonResponse
    {
        if (!$ico || strlen($ico) != 8 || !preg_match('/^\d+$/', $ico)) {
            return new JsonResponse(['statusText' => $translator->trans('Špatný formát IČO')]);
        }

        $aresEndpoint = self::ARES_ENDPOINT . $ico;

        $data = file_get_contents($aresEndpoint);

        if ($data === false) {
            return new JsonResponse(['statusText' => $translator->trans('Požadovaná data nenalezena')]);
        }

        $data = json_decode($data, true);

        if (!$data or !isset($data['sidlo']) or !isset($data["obchodniJmeno"])) {
            return new JsonResponse(['statusText' => $translator->trans('Nebylo možné načíst data')]);
        }

        $street = $data["sidlo"]["nazevUlice"] . " " . $data["sidlo"]["cisloDomovni"];

        if (isset($data["sidlo"]["cisloOrientacni"])) {
            $street .= "/" . $data["sidlo"]["cisloOrientacni"];
        }

        $return = [
            'city' => $data["sidlo"]["nazevObce"],
            'street' => $street,
            'zip' => $data["sidlo"]["psc"],
            'company' => $data["obchodniJmeno"],
            'dic' => $data["dic"] ?? null,
        ];

        return new JsonResponse($return);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/zakaznik/certifikaty', name: 'client_section_certificates', options: ['expose' => true])]
    public function certificates(
        ClientRepository  $clientRepository,
        VoucherRepository $voucherRepository,
        Registry          $workflowRegistry,
    ): Response
    {
        if (!$user = $this->getUser()) return $this->redirectToRoute('web_homepage');
        if (!$client = $clientRepository->find($user)) return $this->redirectToRoute('web_homepage');

        $vouchers = $voucherRepository->findAllForClient($client);
        $voucherMetadata = [];

        // Get metadata for the vouchers
        foreach ($vouchers as $voucher) {
            $workflow = $workflowRegistry->get($voucher);
            $metadataStore = $workflow->getMetadataStore();

            $description = $metadataStore->getMetadata('description', $voucher->getState()) ?? 'No description';
            $short_description = $metadataStore->getMetadata('short_description', $voucher->getState()) ?? 'No short description';
            $class = $metadataStore->getMetadata('class', $voucher->getState()) ?? 'default-class';

            $voucherMetadata[$voucher->getId()] = [
                'state' => $voucher->getState(),
                'description' => $description,
                'short_description' => $short_description,
                'class' => $class,
                'is_usable' => $workflow->can($voucher, 'use'),
            ];
        }

        return $this->render('client-section/certificates.html.twig', [
            'client' => $client,
            'vouchers' => $vouchers,
            'voucherMetadata' => $voucherMetadata,
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/voucher/download/{voucher}', name: 'voucher_download')]
    public function downloadVoucher(
        Voucher          $voucher,
        CertificateMaker $certificateMaker,
        Registry         $workflowRegistry,
    ): Response
    {
        if ($voucher->getPurchaseIssued()->getClient() !== $this->getUser()) {
            throw $this->createAccessDeniedException('Nemáte oprávnění ke stažení tohoto dárkového certifikátu.');
        }

        $wf = $workflowRegistry->get($voucher);
        if (!$wf->can($voucher, 'use')) {
            throw $this->createAccessDeniedException('Tento dárkový certifikát není platný pro stažení.');
        }

        $pdfContent = $certificateMaker->createCertificate($voucher);

        return new Response($pdfContent, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="voucher_' . $voucher->getId() . '.pdf"',
        ]);
    }
}

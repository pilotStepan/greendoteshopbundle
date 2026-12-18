<?php

namespace Greendot\EshopBundle\Tests\Parcel\Integration;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Greendot\EshopBundle\Parcel\Exception\PermanentParcelException;
use Symfony\Component\HttpClient\Response\MockResponse;
use Greendot\EshopBundle\Parcel\Integration\CzechPostBalikovnaParcel;
use Greendot\EshopBundle\Parcel\ParcelDeliveryStateEnum;
use Greendot\EshopBundle\Parcel\TransportationAPI;
use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\Entity\Project\Transportation;
use Greendot\EshopBundle\Entity\Project\Branch;
use Greendot\EshopBundle\Entity\Project\Client;
use Greendot\EshopBundle\Entity\Project\PurchaseAddress;
use Greendot\EshopBundle\Entity\Project\PaymentType;
use Greendot\EshopBundle\Entity\Project\Currency;
use Greendot\EshopBundle\Enum\PaymentTypeActionGroup;
use Greendot\EshopBundle\Money\Money;
use Greendot\EshopBundle\Service\Price\PurchasePrice;
use Greendot\EshopBundle\Service\Price\PurchasePriceFactory;

class CzechPostBalikovnaParcelTest extends TestCase
{
    private function makeTransportation(string $secretKeyBase64, ?string $token = 'api-token-123'): Transportation
    {
        $t = $this->createMock(Transportation::class);
        $t->method('getSecretKey')->willReturn($secretKeyBase64);
        $t->method('getToken')->willReturn($token);
        return $t;
    }

    private function makeBranch(
        string $street = 'Balíkovna ulice 5',
        string $city = 'Brno',
        string $zip = '60200',
    ): Branch {
        $branchTransportation = $this->createMock(Transportation::class);
        $branchTransportation->method('getTransportationAPI')->willReturn(TransportationAPI::CP_BALIKOVNA);

        $b = $this->createMock(Branch::class);
        $b->method('getProviderId')->willReturn('czechpost_10000');
        $b->method('getStreet')->willReturn($street);
        $b->method('getCity')->willReturn($city);
        $b->method('getZip')->willReturn($zip);
        $b->method('getTransportation')->willReturn($branchTransportation);
        return $b;
    }

    private function makeAddress(): PurchaseAddress
    {
        $a = $this->createMock(PurchaseAddress::class);
        $a->method('getShipName')->willReturn(null);
        $a->method('getShipSurname')->willReturn(null);
        $a->method('getShipCompany')->willReturn(null);
        $a->method('getCompany')->willReturn(null);
        return $a;
    }

    private function makePaymentType(bool $isCod): PaymentType
    {
        $p = $this->createMock(PaymentType::class);
        $p->method('getActionGroup')->willReturn(
            $isCod ? PaymentTypeActionGroup::ON_DELIVERY : PaymentTypeActionGroup::CARD_PAYMENT
        );
        return $p;
    }

    private function makePurchase(
        Transportation $transportation,
        Branch $branch,
        bool $isCod = false,
        string $transportNumber = 'NB1234567890A',
        ?string $currencyIso = 'CZK',
    ): Purchase {
        $client = $this->createMock(Client::class);
        $client->method('getId')->willReturn(42);
        $client->method('getName')->willReturn('John');
        $client->method('getSurname')->willReturn('Doe');
        $client->method('getMail')->willReturn('john@example.com');
        $client->method('getPhone')->willReturn('+420777123456');

        $purchase = $this->createMock(Purchase::class);
        $purchase->method('getId')->willReturn(123);
        $purchase->method('getOrderNumber')->willReturn(5001);
        $purchase->method('getDateIssue')->willReturn(new DateTimeImmutable('2024-01-15'));
        $purchase->method('getTransportation')->willReturn($transportation);
        $purchase->method('getBranch')->willReturn($branch);
        $purchase->method('getClient')->willReturn($client);
        $purchase->method('getPurchaseAddress')->willReturn($this->makeAddress());
        $purchase->method('getPaymentType')->willReturn($this->makePaymentType($isCod));
        $purchase->method('getTransportNumber')->willReturn($transportNumber);
        $purchase->method('getCurrency')->willReturn($currencyIso !== null ? $this->makeCurrency($currencyIso) : null);
        return $purchase;
    }

    private function makePriceFactory(float $price = 500.0, string $iso = 'CZK'): PurchasePriceFactory
    {
        $calculator = $this->createMock(PurchasePrice::class);
        $calculator->method('setVatCalculationType')->willReturnSelf();
        $calculator->method('setDiscountCalculationType')->willReturnSelf();
        $calculator->method('setVoucherCalculationType')->willReturnSelf();
        $calculator->method('getMoney')->willReturn(new Money($price, $iso));

        $factory = $this->createMock(PurchasePriceFactory::class);
        $factory->method('create')->willReturn($calculator);
        return $factory;
    }

    private function makeCurrency(string $iso = 'CZK'): Currency
    {
        $currency = $this->createMock(Currency::class);
        $currency->method('getIso')->willReturn($iso);
        return $currency;
    }

    private function makeService(MockHttpClient $httpClient, bool $enabled = true, string $environment = 'test', string $iso = 'CZK'): CzechPostBalikovnaParcel
    {
        return new CzechPostBalikovnaParcel(
            $httpClient,
            new NullLogger(),
            $this->makePriceFactory(iso: $iso),
            'M06391',
            '18000',
            $environment,
            $enabled,
        );
    }

    private static function successResponse(string $parcelCode = 'NB1234567890A'): string
    {
        return json_encode([
            'responseHeader' => [
                'resultParcelData' => [
                    ['recordNumber' => '1', 'parcelCode' => $parcelCode],
                ],
            ],
        ]);
    }

    private static function statusResponse(string $statusId, string $reasonId = '1', string $date = '2024-01-16T10:00:00+01:00'): string
    {
        return json_encode([
            'idParcel' => 'NB1234567890A',
            'parcelStatus' => [
                'statusID' => $statusId,
                'reasonID' => $reasonId,
                'date' => $date,
                'statusDescription' => 'desc',
            ],
        ]);
    }

    public function testCreateParcel_returnsParcelCode(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(self::successResponse('NB1234567890A')));

        $result = $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), $this->makeBranch())
        );

        $this->assertSame('NB1234567890A', $result);
    }

    public function testCreateParcel_postsToParcelServiceEndpoint(): void
    {
        $capturedUrl = null;
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$capturedUrl) {
            $capturedUrl = $url;
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient, environment: 'prod')->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), $this->makeBranch())
        );

        $this->assertSame('https://b2b.postaonline.cz:444/restservices/ZSKService/v1/parcelService', $capturedUrl);
    }

    public function testCreateParcel_usesSandboxUrlInTestEnvironment(): void
    {
        $capturedUrl = null;
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$capturedUrl) {
            $capturedUrl = $url;
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient, environment: 'test')->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), $this->makeBranch())
        );

        $this->assertStringStartsWith('https://b2b-test.postaonline.cz:444/restservices/ZSKService/v1/', $capturedUrl);
    }

    public function testCreateParcel_usesSandboxUrlInStageEnvironment(): void
    {
        $capturedUrl = null;
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$capturedUrl) {
            $capturedUrl = $url;
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient, environment: 'stage')->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), $this->makeBranch())
        );

        $this->assertStringStartsWith('https://b2b-test.postaonline.cz:444/restservices/ZSKService/v1/', $capturedUrl);
    }

    public function testCreateParcel_usesPrefixNbAndFixedBalikovnaAddress(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), $this->makeBranch())
        );

        $decoded = json_decode($capturedBody, true);
        $parcelParam = $decoded['parcelServiceData']['parcelParams'];
        $address = $decoded['parcelServiceData']['parcelAddress']['address'];

        $this->assertSame('NB', $parcelParam['prefixParcelCode']);
        $this->assertSame('1.00', $parcelParam['weight']);
        $this->assertSame('VS 5001', $parcelParam['note']);
        $this->assertSame(['street' => 'Balíkovna', 'zipCode' => '10000'], $address);
    }

    public function testCreateParcel_sendsCustomerIdAndPostCode(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), $this->makeBranch())
        );

        $decoded = json_decode($capturedBody, true);
        $header = $decoded['parcelServiceHeader']['parcelServiceHeaderCom'];

        $this->assertSame('M06391', $header['customerID']);
        $this->assertSame('18000', $header['postCode']);
    }

    public function testCreateParcel_transmissionDateIsTodayNotTheOrderDate(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $before = (new \DateTime())->format('Y-m-d');
        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), $this->makeBranch()) // issued 2024-01-15
        );
        $after = (new \DateTime())->format('Y-m-d');

        $transmissionDate = json_decode($capturedBody, true)['parcelServiceHeader']['parcelServiceHeaderCom']['transmissionDate'];

        $this->assertContains($transmissionDate, [$before, $after]);
    }

    public function testCreateParcel_codOrder_includesCodServiceCode(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), $this->makeBranch(), isCod: true)
        );

        $decoded = json_decode($capturedBody, true);
        $parcelParam = $decoded['parcelServiceData']['parcelParams'];

        $this->assertEquals(500.0, $parcelParam['amount']);
        $this->assertSame('5001', $parcelParam['vsVoucher']);
        $this->assertContains('41', $decoded['parcelServiceData']['parcelServices']);
    }

    public function testCreateParcel_defaultCzkPurchase_sendsCzkCurrency(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), $this->makeBranch())
        );

        $decoded = json_decode($capturedBody, true);
        $this->assertSame('CZK', $decoded['parcelServiceData']['parcelParams']['currency']);
    }

    public function testCreateParcel_nonCzkPurchase_throwsPermanentParcelExceptionWithoutCallingApi(): void
    {
        $called = false;
        $httpClient = new MockHttpClient(function () use (&$called) {
            $called = true;
            return new MockResponse(self::successResponse());
        });

        $service = $this->makeService($httpClient, iso: 'EUR');

        try {
            $service->createParcel($this->makePurchase(
                $this->makeTransportation('c2VjcmV0'),
                $this->makeBranch(),
                currencyIso: 'EUR',
            ));
            $this->fail('Expected PermanentParcelException for a non-CZK purchase currency');
        } catch (PermanentParcelException $e) {
            $this->assertStringContainsString('CZK', $e->getMessage());
        }

        $this->assertFalse($called, 'Czech Post Balíkovna must not be called for a non-CZK purchase');
    }

    public function testCreateParcel_noCurrencySnapshot_throwsPermanentParcelException(): void
    {
        $service = $this->makeService(new MockHttpClient());

        $this->expectException(PermanentParcelException::class);

        $service->createParcel($this->makePurchase(
            $this->makeTransportation('c2VjcmV0'),
            $this->makeBranch(),
            currencyIso: null,
        ));
    }

    public function testCreateParcel_nonCodOrder_excludesCodServiceCode(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), $this->makeBranch(), isCod: false)
        );

        $decoded = json_decode($capturedBody, true);
        $parcelParam = $decoded['parcelServiceData']['parcelParams'];

        $this->assertSame(0, $parcelParam['amount']);
        $this->assertArrayNotHasKey('vsVoucher', $parcelParam);
        $this->assertNotContains('41', $decoded['parcelServiceData']['parcelServices']);
    }

    public function testCreateParcel_noBranch_throwsPermanentParcelException(): void
    {
        $purchase = $this->createMock(Purchase::class);
        $purchase->method('getTransportation')->willReturn($this->makeTransportation('c2VjcmV0'));
        $purchase->method('getBranch')->willReturn(null);
        $purchase->method('getId')->willReturn(123);
        $purchase->method('getOrderNumber')->willReturn(5001);

        $this->expectException(PermanentParcelException::class);

        $this->makeService(new MockHttpClient())->createParcel($purchase);
    }

    public function testCreateParcel_missingParcelCode_throwsRuntimeException(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(json_encode(['responseHeader' => ['resultParcelData' => []]])));

        $this->expectException(RuntimeException::class);

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), $this->makeBranch())
        );
    }

    public function testGetParcelStatus_sendsGetRequestToZskServiceIdParcelEndpoint(): void
    {
        $capturedMethod = null;
        $capturedUrl = null;
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$capturedMethod, &$capturedUrl) {
            $capturedMethod = $method;
            $capturedUrl = $url;
            return new MockResponse(self::statusResponse('11', '00'));
        });

        $this->makeService($httpClient, environment: 'prod')->getParcelStatus(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), $this->makeBranch(), transportNumber: 'NB1234567890A')
        );

        $this->assertSame('GET', $capturedMethod);
        $this->assertSame(
            'https://b2b.postaonline.cz:444/restservices/ZSKService/v1/parcelStatuses/current/idParcel/NB1234567890A',
            $capturedUrl
        );
    }

    public function testGetParcelStatus_statusIdP2_returnsReadyForPickup(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(self::statusResponse('P2', '01')));

        $result = $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), $this->makeBranch())
        );

        $this->assertSame(ParcelDeliveryStateEnum::READY_FOR_PICKUP, $result->state);
        $this->assertFalse($result->state->isFinal());
    }

    public function testGetParcelStatus_statusId51ReasonId20_returnsReadyForPickup(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(self::statusResponse('51', '20')));

        $result = $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), $this->makeBranch())
        );

        $this->assertSame(ParcelDeliveryStateEnum::READY_FOR_PICKUP, $result->state);
        $this->assertFalse($result->state->isFinal());
    }

    public function testGetParcelStatus_statusId91_returnsDelivered(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(self::statusResponse('91', '50')));

        $result = $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), $this->makeBranch())
        );

        $this->assertSame(ParcelDeliveryStateEnum::DELIVERED, $result->state);
        $this->assertTrue($result->state->isFinal());
    }

    public function testGetParcelStatus_unmappedCode_fallsBackToUnknown(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(self::statusResponse('999')));

        $result = $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), $this->makeBranch())
        );

        $this->assertSame(ParcelDeliveryStateEnum::UNKNOWN, $result->state);
        $this->assertFalse($result->state->isFinal());
    }

    public function testSupports_whenEnabled_returnsTrueForBalikovnaOnly(): void
    {
        $service = $this->makeService(new MockHttpClient(), enabled: true);

        $this->assertTrue($service->supports(TransportationAPI::CP_BALIKOVNA));
        $this->assertFalse($service->supports(TransportationAPI::CP_DO_RUKY));
    }

    public function testSupports_whenDisabled_returnsFalse(): void
    {
        $service = $this->makeService(new MockHttpClient(), enabled: false);

        $this->assertFalse($service->supports(TransportationAPI::CP_BALIKOVNA));
    }

    public function testSupports_neverMatchesOtherCarrier(): void
    {
        $service = $this->makeService(new MockHttpClient(), enabled: true);

        $this->assertFalse($service->supports(TransportationAPI::DPD));
        $this->assertFalse($service->supports(TransportationAPI::PACKETA));
    }

    public function testCreateParcel_httpStatus400_throwsPermanentException(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(json_encode(['error' => 'bad request']), ['http_code' => 400]));

        $this->expectException(PermanentParcelException::class);

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), $this->makeBranch())
        );
    }

    public function testSupportsStatusPolling_withTransportNumber_returnsTrue(): void
    {
        $service = $this->makeService(new MockHttpClient());

        $this->assertTrue($service->supportsStatusPolling(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), $this->makeBranch())
        ));
    }

    public function testSupportsStatusPolling_withoutTransportNumber_returnsFalse(): void
    {
        $service = $this->makeService(new MockHttpClient());

        $this->assertFalse($service->supportsStatusPolling(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), $this->makeBranch(), transportNumber: '')
        ));
    }
}

<?php

namespace Greendot\EshopBundle\Tests\Parcel\Integration;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Greendot\EshopBundle\Parcel\Exception\PermanentParcelException;
use Greendot\EshopBundle\Parcel\Exception\TransientParcelException;
use Greendot\EshopBundle\Parcel\Integration\DpdParcel;
use Greendot\EshopBundle\Parcel\ParcelDeliveryStateEnum;
use Greendot\EshopBundle\Parcel\TransportationAPI;
use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\Entity\Project\Transportation;
use Greendot\EshopBundle\Entity\Project\Client;
use Greendot\EshopBundle\Entity\Project\PurchaseAddress;
use Greendot\EshopBundle\Entity\Project\PaymentType;
use Greendot\EshopBundle\Entity\Project\Currency;
use Greendot\EshopBundle\Enum\PaymentTypeActionGroup;
use Greendot\EshopBundle\Money\Money;
use Greendot\EshopBundle\Service\Price\PurchasePrice;
use Greendot\EshopBundle\Service\Price\PurchasePriceFactory;

class DpdParcelTest extends TestCase
{
    private function makeTransportation(string $jwt): Transportation
    {
        $t = $this->createMock(Transportation::class);
        $t->method('getSecretKey')->willReturn($jwt);
        return $t;
    }

    private function makeAddress(string $country = 'cz'): PurchaseAddress
    {
        $a = $this->createMock(PurchaseAddress::class);
        $a->method('getCountry')->willReturn($country);
        $a->method('getShipCountry')->willReturn($country);
        $a->method('getShipName')->willReturn('John');
        $a->method('getShipSurname')->willReturn('Doe');
        $a->method('getShipCompany')->willReturn(null);
        $a->method('getShipStreet')->willReturn('Testovací 123');
        $a->method('getShipCity')->willReturn('Praha');
        $a->method('getShipZip')->willReturn('100 00');
        return $a;
    }

    /**
     * Most orders ship to the billing address, so the ship_* override fields are null
     * and the DPD API call must fall back to the base street/city/zip/company fields.
     */
    private function makeAddressWithoutShipOverride(string $country = 'cz'): PurchaseAddress
    {
        $a = $this->createMock(PurchaseAddress::class);
        $a->method('getCountry')->willReturn($country);
        $a->method('getShipCountry')->willReturn(null);
        $a->method('getShipName')->willReturn(null);
        $a->method('getShipSurname')->willReturn(null);
        $a->method('getShipCompany')->willReturn(null);
        $a->method('getShipStreet')->willReturn(null);
        $a->method('getShipCity')->willReturn(null);
        $a->method('getShipZip')->willReturn(null);
        $a->method('getCompany')->willReturn('Acme s.r.o.');
        $a->method('getDeliveryCompany')->willReturn('Acme s.r.o.');
        $a->method('getStreet')->willReturn('Hlavní 1');
        $a->method('getCity')->willReturn('Brno');
        $a->method('getZip')->willReturn('602 00');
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
        bool $isCod = false,
        string $country = 'cz',
        string $transportNumber = '13955081839853',
        ?string $shipmentId = '52172',
        ?PurchaseAddress $address = null,
        ?string $currencyIso = 'CZK',
    ): Purchase&MockObject {
        $client = $this->createMock(Client::class);
        $client->method('getName')->willReturn('John');
        $client->method('getSurname')->willReturn('Doe');
        $client->method('getMail')->willReturn('john@example.com');
        $client->method('getPhone')->willReturn('+420777123456');

        $purchase = $this->createMock(Purchase::class);
        $purchase->method('getId')->willReturn(123);
        $purchase->method('getOrderNumber')->willReturn(5001);
        $purchase->method('getTransportation')->willReturn($transportation);
        $purchase->method('getClient')->willReturn($client);
        $purchase->method('getPurchaseAddress')->willReturn($address ?? $this->makeAddress($country));
        $purchase->method('getPaymentType')->willReturn($this->makePaymentType($isCod));
        $purchase->method('getTransportNumber')->willReturn($transportNumber);
        $purchase->method('getShipmentId')->willReturn($shipmentId);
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

    private function makeService(MockHttpClient $httpClient, string $environment = 'test', bool $enabled = true, string $iso = 'CZK'): DpdParcel
    {
        return new DpdParcel(
            $httpClient,
            new NullLogger(),
            $this->makePriceFactory(iso: $iso),
            'TestCustomer',
            '56',
            $environment,
            $enabled,
        );
    }

    /**
     * Returns 214.0 when called without services included (the buggy, VAT-exclusive,
     * shipping-exclusive price) and 353.94 when called with services included (the
     * correct, VAT-inclusive price + shipping the courier should actually collect).
     */
    private function makeCodAwarePriceFactory(string $iso = 'CZK'): PurchasePriceFactory
    {
        $calculator = $this->createMock(PurchasePrice::class);
        $calculator->method('setVatCalculationType')->willReturnSelf();
        $calculator->method('setDiscountCalculationType')->willReturnSelf();
        $calculator->method('setVoucherCalculationType')->willReturnSelf();
        $calculator->method('getMoney')->willReturnCallback(
            static fn(bool $includeServices = false): Money => new Money($includeServices ? 353.94 : 214.0, $iso)
        );

        $factory = $this->createMock(PurchasePriceFactory::class);
        $factory->method('create')->willReturn($calculator);
        return $factory;
    }

    private function makeServiceWithCodAwarePricing(MockHttpClient $httpClient, string $environment = 'test', bool $enabled = true, string $iso = 'CZK'): DpdParcel
    {
        return new DpdParcel(
            $httpClient,
            new NullLogger(),
            $this->makeCodAwarePriceFactory($iso),
            'TestCustomer',
            '56',
            $environment,
            $enabled,
        );
    }

    private static function successResponse(int $shipmentId = 52172): string
    {
        return json_encode([
            'transactionId' => 4383,
            'shipmentResults' => [
                [
                    'numOrder' => 1,
                    'shipmentId' => $shipmentId,
                    'mpsId' => '13955081839853',
                    'labelFile' => 'data:application/pdf;base64,',
                ],
            ],
        ]);
    }

    private static function statusResponse(int $shipmentId = 52172, int $status = 2): string
    {
        return json_encode([
            'transactionId' => 4399,
            'shipment' => [
                'shipmentId' => $shipmentId,
                'status' => $status,
            ],
        ]);
    }

    public function testCreateParcel_returnsMpsIdAsCustomerFacingTrackingNumber(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(self::successResponse(52172)));

        $result = $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('jwt123'))
        );

        $this->assertSame('13955081839853', $result);
    }

    public function testCreateParcel_storesShipmentIdViaAdditionalInfo(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(self::successResponse(52172)));

        $purchase = $this->makePurchase($this->makeTransportation('jwt123'));
        $purchase->expects($this->once())->method('setShipmentId')->with('52172');

        $this->makeService($httpClient)->createParcel($purchase);
    }

    public function testCreateParcel_sendsBearerAuthorizationHeader(): void
    {
        $capturedHeaders = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedHeaders) {
            $capturedHeaders = $options['headers'] ?? [];
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('jwt-secret'))
        );

        $this->assertContains('Authorization: Bearer jwt-secret', $capturedHeaders);
    }

    public function testCreateParcel_sendsCustomerIdAndSenderAddressId(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('jwt123'))
        );

        $decoded = json_decode($capturedBody, true);
        $this->assertArrayNotHasKey('buCode', $decoded);
        $this->assertSame('TestCustomer', $decoded['customerId']);
        $this->assertSame(56, $decoded['shipments'][0]['senderAddressId']);
        $this->assertSame('Praha', $decoded['shipments'][0]['receiver']['city']);
        $this->assertSame('10000', $decoded['shipments'][0]['receiver']['zipCode']);
        $this->assertSame('Testovací 123', $decoded['shipments'][0]['receiver']['street']);
    }

    public function testCreateParcel_noShipOverride_fallsBackToBaseAddressFields(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('jwt123'), address: $this->makeAddressWithoutShipOverride())
        );

        $decoded = json_decode($capturedBody, true);
        $this->assertSame('Hlavní 1', $decoded['shipments'][0]['receiver']['street']);
        $this->assertSame('Brno', $decoded['shipments'][0]['receiver']['city']);
        $this->assertSame('60200', $decoded['shipments'][0]['receiver']['zipCode']);
        $this->assertSame('Acme s.r.o.', $decoded['shipments'][0]['receiver']['companyName']);
    }

    public function testCreateParcel_longCompanyName_isTruncatedTo35Chars(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $address = $this->createMock(PurchaseAddress::class);
        $address->method('getCountry')->willReturn('cz');
        $address->method('getDeliveryCompany')->willReturn('Grand Hotel Marienbad Betriebs s.r.o.');
        $address->method('getShipStreet')->willReturn('Testovací 123');
        $address->method('getShipCity')->willReturn('Praha');
        $address->method('getShipZip')->willReturn('100 00');

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('jwt123'), address: $address)
        );

        $decoded = json_decode($capturedBody, true);
        $this->assertSame('Grand Hotel Marienbad Betriebs s.r.', $decoded['shipments'][0]['receiver']['companyName']);
    }

    /**
     * Order 14049: billing address is a company, the parcel goes to a private shipping address
     * without a company. The billing company must not end up on the DPD label.
     */
    public function testCreateParcel_shippingAddressWithoutCompany_doesNotSendBillingCompany(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $address = (new PurchaseAddress())
            ->setCompany('Grand Hotel Marienbad Betriebs s.r.o.')
            ->setStreet('Opletalova 1402')
            ->setCity('Praha')
            ->setZip('11000')
            ->setCountry('cz')
            ->setShipName('Lucia')
            ->setShipSurname('Skala')
            ->setShipStreet('Ruská 123')
            ->setShipCity('Mariánské Lázně')
            ->setShipZip('35301')
            ->setShipCountry('cz');

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('jwt123'), address: $address)
        );

        $receiver = json_decode($capturedBody, true)['shipments'][0]['receiver'];
        $this->assertNull($receiver['companyName']);
        $this->assertSame('Ruská 123', $receiver['street']);
        $this->assertSame('Mariánské Lázně', $receiver['city']);
    }

    public function testCreateParcel_codOrder_includesCod(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('jwt123'), isCod: true)
        );

        $decoded = json_decode($capturedBody, true);
        $this->assertArrayHasKey('service', $decoded['shipments'][0]);
        $this->assertSame('101', $decoded['shipments'][0]['service']['mainServiceCode']);
        $this->assertSame('CZK', $decoded['shipments'][0]['service']['additionalService']['cod']['currency']);
        $this->assertSame('5001', $decoded['shipments'][0]['service']['additionalService']['cod']['reference']);
        $this->assertSame('Even', $decoded['shipments'][0]['service']['additionalService']['cod']['split']);
    }

    public function testCreateParcel_codOrder_sendsCodAmountIncludingVatAndShipping(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $this->makeServiceWithCodAwarePricing($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('jwt123'), isCod: true)
        );

        $decoded = json_decode($capturedBody, true);

        $this->assertEquals('353.94', $decoded['shipments'][0]['service']['additionalService']['cod']['amount']);
    }

    public function testCreateParcel_eurPurchase_sendsEurCod(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $this->makeServiceWithCodAwarePricing($httpClient, iso: 'EUR')->createParcel(
            $this->makePurchase($this->makeTransportation('jwt123'), isCod: true, country: 'sk')
        );

        $decoded = json_decode($capturedBody, true);

        $this->assertEquals('353.94', $decoded['shipments'][0]['service']['additionalService']['cod']['amount']);
        $this->assertSame('EUR', $decoded['shipments'][0]['service']['additionalService']['cod']['currency']);
    }

    public function testCreateParcel_nonCodOrder_sendsMainServiceCodeWithoutAdditionalService(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('jwt123'), isCod: false)
        );

        $decoded = json_decode($capturedBody, true);
        $this->assertSame('101', $decoded['shipments'][0]['service']['mainServiceCode']);
        $this->assertArrayNotHasKey('additionalService', $decoded['shipments'][0]['service']);
    }

    public function testCreateParcel_noCurrencySnapshot_throwsPermanentParcelException(): void
    {
        $this->expectException(PermanentParcelException::class);

        $this->makeService(new MockHttpClient())->createParcel(
            $this->makePurchase($this->makeTransportation('jwt123'), currencyIso: null)
        );
    }

    public function testCreateParcel_missingShipmentId_throwsRuntimeException(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(json_encode(['transactionId' => 1, 'shipmentResults' => []])));

        $this->expectException(RuntimeException::class);

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('jwt123'))
        );
    }

    public function testCreateParcel_missingShipmentIdOnServerError_throwsTransientException(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(json_encode(['shipmentResults' => []]), ['http_code' => 503]));

        $this->expectException(TransientParcelException::class);

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('jwt123'))
        );
    }

    // DPD answers invalid shipment data with HTTP 400 and per-field messages; retrying the same payload cannot succeed
    public function testCreateParcel_validationErrorHttp400_throwsPermanentException(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(
            json_encode(['create.shipmentRequest.shipments[0].receiver.city' => 'MSG1: This field is required.']),
            ['http_code' => 400],
        ));

        $this->expectException(PermanentParcelException::class);
        $this->expectExceptionMessage('MSG1: This field is required.');

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('jwt123'))
        );
    }

    public function testCreateParcel_nonJsonResponse_throwsRuntimeException(): void
    {
        $httpClient = new MockHttpClient(new MockResponse('<html>Bad Gateway</html>', ['http_code' => 502]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('non-JSON response (HTTP 502)');

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('jwt123'))
        );
    }

    public function testCreateParcel_emptyResponseBody_throwsRuntimeException(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(''));

        $this->expectException(RuntimeException::class);

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('jwt123'))
        );
    }

    public function testCreateParcel_usesProdUrlInProdEnvironment(): void
    {
        $capturedUrl = null;
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$capturedUrl) {
            $capturedUrl = $url;
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient, environment: 'prod')->createParcel(
            $this->makePurchase($this->makeTransportation('jwt123'))
        );

        $this->assertStringStartsWith('https://shipping.dpdgroup.com/api/v1.1/', $capturedUrl);
    }

    public function testCreateParcel_usesSandboxUrlInStageEnvironment(): void
    {
        $capturedUrl = null;
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$capturedUrl) {
            $capturedUrl = $url;
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient, environment: 'stage')->createParcel(
            $this->makePurchase($this->makeTransportation('jwt123'))
        );

        $this->assertStringStartsWith('https://nst-preprod.dpsin.dpdgroup.com/api/v1.1/', $capturedUrl);
    }

    public function testGetParcelStatus_statusCodeMinus1_returnsCancelled(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(self::statusResponse(52172, -1)));

        $result = $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('jwt123'))
        );

        $this->assertSame(ParcelDeliveryStateEnum::CANCELLED, $result->state);
        $this->assertTrue($result->state->isFinal());
    }

    public function testGetParcelStatus_statusCode0_draft_returnsReceivedData(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(self::statusResponse(52172, 0)));

        $result = $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('jwt123'))
        );

        $this->assertSame(ParcelDeliveryStateEnum::RECEIVED_DATA, $result->state);
        $this->assertFalse($result->state->isFinal());
    }

    public function testGetParcelStatus_statusCode1_withPickup_returnsReceivedData(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(self::statusResponse(52172, 1)));

        $result = $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('jwt123'))
        );

        $this->assertSame(ParcelDeliveryStateEnum::RECEIVED_DATA, $result->state);
        $this->assertFalse($result->state->isFinal());
    }

    public function testGetParcelStatus_statusCode2_printed_returnsInTransit(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(self::statusResponse(52172, 2)));

        $result = $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('jwt123'))
        );

        $this->assertSame(ParcelDeliveryStateEnum::IN_TRANSIT, $result->state);
        $this->assertFalse($result->state->isFinal());
    }

    public function testGetParcelStatus_unmappedCode_fallsBackToUnknown(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(self::statusResponse(52172, 99)));

        $result = $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('jwt123'))
        );

        $this->assertSame(ParcelDeliveryStateEnum::UNKNOWN, $result->state);
        $this->assertFalse($result->state->isFinal());
    }

    public function testGetParcelStatus_shipmentNotFound_throwsRuntimeException(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(json_encode(['transactionId' => 1])));

        $this->expectException(RuntimeException::class);

        $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('jwt123'))
        );
    }

    // A purchase whose parcel was filled in manually via CMS may carry a human-readable
    // transport number but no numeric shipmentId - DPD's status API can't work with that,
    // so it must fail fast (permanently) instead of calling GET /shipments/0.
    public function testGetParcelStatus_noShipmentId_throwsPermanentExceptionWithoutHttpCall(): void
    {
        $called = false;
        $httpClient = new MockHttpClient(function () use (&$called) {
            $called = true;
            return new MockResponse(self::statusResponse());
        });

        $this->expectException(PermanentParcelException::class);

        try {
            $this->makeService($httpClient)->getParcelStatus(
                $this->makePurchase($this->makeTransportation('jwt123'), shipmentId: null)
            );
        } finally {
            $this->assertFalse($called, 'must not call DPD API without a shipmentId');
        }
    }

    public function testGetParcelStatus_blankShipmentId_throwsPermanentException(): void
    {
        $this->expectException(PermanentParcelException::class);

        $this->makeService(new MockHttpClient())->getParcelStatus(
            $this->makePurchase($this->makeTransportation('jwt123'), shipmentId: '')
        );
    }

    public function testGetParcelStatus_httpStatus404_throwsPermanentException(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(
            json_encode(['messages' => [['code' => 'MSG527', 'content' => 'shipmentId does not exist.']]]),
            ['http_code' => 404],
        ));

        $this->expectException(PermanentParcelException::class);

        $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('jwt123'))
        );
    }

    public function testGetParcelStatus_nonJsonResponse_throwsRuntimeExceptionWithStatusCode(): void
    {
        $httpClient = new MockHttpClient(new MockResponse('Not Found', ['http_code' => 404]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('non-JSON response (HTTP 404)');

        $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('jwt123'))
        );
    }

    public function testGetParcelStatus_emptyResponseBody_throwsRuntimeException(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(''));

        $this->expectException(RuntimeException::class);

        $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('jwt123'))
        );
    }

    public function testGetParcelStatus_sendsGetRequestToShipmentIdEndpoint(): void
    {
        $capturedMethod = null;
        $capturedUrl = null;
        $capturedOptions = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedMethod, &$capturedUrl, &$capturedOptions) {
            $capturedMethod = $method;
            $capturedUrl = $url;
            $capturedOptions = $options;
            return new MockResponse(self::statusResponse(52172, 2));
        });

        $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('jwt123'), shipmentId: '52172')
        );

        $this->assertSame('GET', $capturedMethod);
        $this->assertStringEndsWith('shipments/52172', $capturedUrl);
        $this->assertArrayNotHasKey('body', $capturedOptions);
    }

    public function testSupports_whenEnabled_returnsTrueForDpd(): void
    {
        $service = $this->makeService(new MockHttpClient(), enabled: true);

        $this->assertTrue($service->supports(TransportationAPI::DPD));
    }

    public function testSupports_whenDisabled_returnsFalse(): void
    {
        $service = $this->makeService(new MockHttpClient(), enabled: false);

        $this->assertFalse($service->supports(TransportationAPI::DPD));
    }

    public function testSupports_neverMatchesOtherCarrier(): void
    {
        $service = $this->makeService(new MockHttpClient(), enabled: true);

        $this->assertFalse($service->supports(TransportationAPI::PACKETA));
    }

    public function testSupportsStatusPolling_withNumericShipmentId_returnsTrue(): void
    {
        $service = $this->makeService(new MockHttpClient());

        $this->assertTrue($service->supportsStatusPolling(
            $this->makePurchase($this->makeTransportation('jwt123'), shipmentId: '52172')
        ));
    }

    public function testSupportsStatusPolling_withoutShipmentId_returnsFalse(): void
    {
        $service = $this->makeService(new MockHttpClient());

        $this->assertFalse($service->supportsStatusPolling(
            $this->makePurchase($this->makeTransportation('jwt123'), shipmentId: null)
        ));
    }
}

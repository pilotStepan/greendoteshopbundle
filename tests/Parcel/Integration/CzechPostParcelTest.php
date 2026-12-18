<?php

namespace Greendot\EshopBundle\Tests\Parcel\Integration;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Greendot\EshopBundle\Parcel\Exception\PermanentParcelException;
use Greendot\EshopBundle\Parcel\Integration\CzechPostParcel;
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

class CzechPostParcelTest extends TestCase
{
    private function makeTransportation(string $secretKeyBase64, ?string $token = 'api-token-123'): Transportation
    {
        $t = $this->createMock(Transportation::class);
        $t->method('getSecretKey')->willReturn($secretKeyBase64);
        $t->method('getToken')->willReturn($token);
        return $t;
    }

    private function makeAddress(): PurchaseAddress
    {
        $a = $this->createMock(PurchaseAddress::class);
        $a->method('getCountry')->willReturn('cz');
        $a->method('getStreet')->willReturn('Testovací 123');
        $a->method('getCity')->willReturn('Praha');
        $a->method('getZip')->willReturn('10000');
        $a->method('getCompany')->willReturn(null);
        return $a;
    }

    /**
     * Customer specified a separate shipping address (ship_* override fields) different
     * from the billing address.
     */
    private function makeAddressWithShipOverride(): PurchaseAddress
    {
        $a = $this->createMock(PurchaseAddress::class);
        $a->method('getCountry')->willReturn('cz');
        $a->method('getStreet')->willReturn('Testovací 123');
        $a->method('getCity')->willReturn('Praha');
        $a->method('getZip')->willReturn('10000');
        $a->method('getCompany')->willReturn(null);
        $a->method('getShipName')->willReturn('Jane');
        $a->method('getShipSurname')->willReturn('Smith');
        $a->method('getShipCompany')->willReturn('Acme s.r.o.');
        $a->method('getDeliveryCompany')->willReturn('Acme s.r.o.');
        $a->method('getShipStreet')->willReturn('Hlavní 1');
        $a->method('getShipCity')->willReturn('Brno');
        $a->method('getShipZip')->willReturn('60200');
        $a->method('getShipCountry')->willReturn('sk');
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
        string $transportNumber = 'DR0639135725M',
        ?PurchaseAddress $address = null,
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
        $purchase->method('getClient')->willReturn($client);
        $purchase->method('getPurchaseAddress')->willReturn($address ?? $this->makeAddress());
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

    private function makeService(MockHttpClient $httpClient, bool $enabled = true, string $environment = 'test', string $iso = 'CZK'): CzechPostParcel
    {
        return new CzechPostParcel(
            $httpClient,
            new NullLogger(),
            $this->makePriceFactory(iso: $iso),
            'M06391',
            '18000',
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

    private function makeServiceWithCodAwarePricing(MockHttpClient $httpClient, bool $enabled = true, string $environment = 'test', string $iso = 'CZK'): CzechPostParcel
    {
        return new CzechPostParcel(
            $httpClient,
            new NullLogger(),
            $this->makeCodAwarePriceFactory($iso),
            'M06391',
            '18000',
            $environment,
            $enabled,
        );
    }

    private static function successResponse(string $parcelCode = 'DR0639135725M'): string
    {
        return json_encode([
            'responseHeader' => [
                'resultParcelData' => [
                    ['recordNumber' => '1', 'parcelCode' => $parcelCode, 'parcelStateResponse' => []],
                ],
            ],
        ]);
    }

    private static function statusResponse(string $statusId, string $reasonId = '1', string $date = '2024-01-16T10:00:00+01:00'): string
    {
        return json_encode([
            'idParcel' => 'DR0639135725M',
            'parcelStatus' => [
                'statusID' => $statusId,
                'reasonID' => $reasonId,
                'date' => $date,
                'statusDescription' => 'desc',
            ],
        ]);
    }

    public function testCreateParcel_handDelivery_returnsParcelCode(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(self::successResponse('DR0639135725M')));

        $result = $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'))
        );

        $this->assertSame('DR0639135725M', $result);
    }

    public function testCreateParcel_shipOverride_usesShippingAddressNotBillingAddress(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), address: $this->makeAddressWithShipOverride())
        );

        $decoded = json_decode($capturedBody, true);
        $parcelData = $decoded['parcelServiceData'];
        $this->assertSame('Jane', $parcelData['parcelAddress']['firstName']);
        $this->assertSame('Smith', $parcelData['parcelAddress']['surname']);
        $this->assertSame('Acme s.r.o.', $parcelData['parcelAddress']['company']);
        $this->assertSame('Hlavní 1', $parcelData['parcelAddress']['address']['street']);
        $this->assertSame('Brno', $parcelData['parcelAddress']['address']['city']);
        $this->assertSame('60200', $parcelData['parcelAddress']['address']['zipCode']);
        $this->assertSame('SK', $parcelData['parcelAddress']['address']['isoCountry']);
    }

    public function testCreateParcel_usesSandboxUrlInTestEnvironment(): void
    {
        $capturedUrl = null;
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$capturedUrl) {
            $capturedUrl = $url;
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient, environment: 'test')->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'))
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
            $this->makePurchase($this->makeTransportation('c2VjcmV0'))
        );

        $this->assertStringStartsWith('https://b2b-test.postaonline.cz:444/restservices/ZSKService/v1/', $capturedUrl);
    }

    public function testCreateParcel_usesProdUrlInProdEnvironment(): void
    {
        $capturedUrl = null;
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$capturedUrl) {
            $capturedUrl = $url;
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient, environment: 'prod')->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'))
        );

        $this->assertStringStartsWith('https://b2b.postaonline.cz:444/restservices/ZSKService/v1/', $capturedUrl);
    }

    public function testCreateParcel_handDelivery_usesPrefixDrAndCustomerAddress(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'))
        );

        $decoded = json_decode($capturedBody, true);
        $parcelParams = $decoded['parcelServiceData']['parcelParams'];
        $address = $decoded['parcelServiceData']['parcelAddress']['address'];

        $this->assertSame('DR', $parcelParams['prefixParcelCode']);
        $this->assertSame('VS 5001', $parcelParams['note']);
        $this->assertSame('Testovací 123', $address['street']);
        $this->assertSame('Praha', $address['city']);
        $this->assertSame('10000', $address['zipCode']);
    }

    public function testCreateParcel_sendsCustomerIdAndPostCode(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'))
        );

        $decoded = json_decode($capturedBody, true);
        $headerCom = $decoded['parcelServiceHeader']['parcelServiceHeaderCom'];

        $this->assertSame('M06391', $headerCom['customerID']);
        $this->assertSame('18000', $headerCom['postCode']);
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
            $this->makePurchase($this->makeTransportation('c2VjcmV0')) // issued 2024-01-15
        );
        $after = (new \DateTime())->format('Y-m-d');

        $transmissionDate = json_decode($capturedBody, true)['parcelServiceHeader']['parcelServiceHeaderCom']['transmissionDate'];

        $this->assertContains($transmissionDate, [$before, $after]);
    }

    public function testCreateParcel_handDelivery_normalizesLowercaseCountryToUppercaseIso(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        // makeAddress() mocks getCountry() returning lowercase 'cz'.
        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'))
        );

        $decoded = json_decode($capturedBody, true);
        $address = $decoded['parcelServiceData']['parcelAddress']['address'];

        $this->assertSame('CZ', $address['isoCountry']);
    }

    public function testCreateParcel_codOrder_includesCodAmountAndServiceCode(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), isCod: true)
        );

        $decoded = json_decode($capturedBody, true);
        $parcelParams = $decoded['parcelServiceData']['parcelParams'];

        $this->assertEquals(500.0, $parcelParams['amount']);
        $this->assertSame('5001', $parcelParams['vsVoucher']);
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
            $this->makePurchase($this->makeTransportation('c2VjcmV0'))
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
            $service->createParcel($this->makePurchase($this->makeTransportation('c2VjcmV0'), currencyIso: 'EUR'));
            $this->fail('Expected PermanentParcelException for a non-CZK purchase currency');
        } catch (PermanentParcelException $e) {
            $this->assertStringContainsString('CZK', $e->getMessage());
        }

        $this->assertFalse($called, 'Czech Post must not be called for a non-CZK purchase');
    }

    public function testCreateParcel_noCurrencySnapshot_throwsPermanentParcelException(): void
    {
        $service = $this->makeService(new MockHttpClient());

        $this->expectException(PermanentParcelException::class);

        $service->createParcel($this->makePurchase($this->makeTransportation('c2VjcmV0'), currencyIso: null));
    }

    public function testCreateParcel_codOrder_sendsCodAmountIncludingVatAndShipping(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $this->makeServiceWithCodAwarePricing($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), isCod: true)
        );

        $decoded = json_decode($capturedBody, true);
        $parcelParams = $decoded['parcelServiceData']['parcelParams'];

        $this->assertEquals(353.94, $parcelParams['amount']);
        // Declared/insured value must stay VAT-and-shipping-exclusive (goods value only).
        $this->assertEquals(214.0, $parcelParams['insuredValue']);
    }

    public function testCreateParcel_nonCodOrder_excludesCodAmountAndServiceCode(): void
    {
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody) {
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), isCod: false)
        );

        $decoded = json_decode($capturedBody, true);
        $parcelParams = $decoded['parcelServiceData']['parcelParams'];

        $this->assertSame(0, $parcelParams['amount']);
        $this->assertArrayNotHasKey('vsVoucher', $parcelParams);
        $this->assertNotContains('41', $decoded['parcelServiceData']['parcelServices']);
    }

    public function testCreateParcel_sendsApiTokenAndHmacAuthorizationHeaders(): void
    {
        $capturedHeaders = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedHeaders) {
            $capturedHeaders = $options['headers'] ?? $options['normalized_headers'] ?? [];
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'))
        );

        $flat = is_array($capturedHeaders) ? implode("\n", array_map(
            fn($k, $v) => is_array($v) ? "$k: " . implode(',', $v) : "$k: $v",
            array_keys($capturedHeaders),
            $capturedHeaders
        )) : (string)$capturedHeaders;

        $this->assertStringContainsString('api-token-123', $flat);
        $this->assertStringContainsString('CP-HMAC-SHA256', $flat);
    }

    public function testCreateParcel_signatureMatchesSpecFormula(): void
    {
        $secretKeyPlain = 'my-secret-key';
        $secretKeyBase64 = base64_encode($secretKeyPlain);

        $capturedHeaders = null;
        $capturedBody = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedHeaders, &$capturedBody) {
            $capturedHeaders = $options['headers'];
            $capturedBody = $options['body'];
            return new MockResponse(self::successResponse());
        });

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation($secretKeyBase64))
        );

        $headerMap = [];
        foreach ($capturedHeaders as $h) {
            [$name, $value] = array_map('trim', explode(':', $h, 2));
            $headerMap[$name] = $value;
        }

        $timestamp = $headerMap['Authorization-Timestamp'];
        $contentSha256 = $headerMap['Authorization-Content-SHA256'];
        $this->assertSame(hash('sha256', $capturedBody), $contentSha256);

        preg_match('/nonce="([^"]+)", signature="([^"]+)"/', $headerMap['Authorization'], $m);
        [, $nonce, $signature] = $m;

        $expected = base64_encode(hash_hmac('sha256', "$contentSha256;$timestamp;$nonce", $secretKeyBase64, true));
        $this->assertSame($expected, $signature);
    }

    public function testCreateParcel_missingParcelCode_throwsRuntimeException(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(json_encode(['responseHeader' => ['resultParcelData' => []]])));

        $this->expectException(RuntimeException::class);

        $this->makeService($httpClient)->createParcel(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'))
        );
    }

    public function testCreateParcel_apiErrorResponse_throwsRuntimeExceptionWithRawResponseBody(): void
    {
        $rawErrorBody = json_encode([[
            'code' => -5,
            'status' => '401',
            'message' => 'Not found any record for provided Api-Token;',
            'date' => '22-06-2026 11:54:41',
            'x-request-id' => '62688e30bbcc1e55',
        ]]);
        $httpClient = new MockHttpClient(new MockResponse($rawErrorBody, ['http_code' => 401]));

        try {
            $this->makeService($httpClient)->createParcel(
                $this->makePurchase($this->makeTransportation('c2VjcmV0'))
            );
            $this->fail('Expected RuntimeException was not thrown');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Not found any record for provided Api-Token', $e->getMessage());
            $this->assertStringContainsString('401', $e->getMessage());
        }
    }

    public function testGetParcelStatus_apiErrorResponse_throwsRuntimeExceptionWithRawResponseBody(): void
    {
        $rawErrorBody = json_encode([[
            'code' => -5,
            'status' => '401',
            'message' => 'Not found any record for provided Api-Token;',
            'date' => '22-06-2026 11:54:41',
            'x-request-id' => '62688e30bbcc1e55',
        ]]);
        $httpClient = new MockHttpClient(new MockResponse($rawErrorBody, ['http_code' => 401]));

        try {
            $this->makeService($httpClient)->getParcelStatus(
                $this->makePurchase($this->makeTransportation('c2VjcmV0'))
            );
            $this->fail('Expected RuntimeException was not thrown');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Not found any record for provided Api-Token', $e->getMessage());
            $this->assertStringContainsString('401', $e->getMessage());
        }
    }

    public function testGetParcelStatus_sendsGetRequestToIdParcelEndpoint(): void
    {
        $capturedMethod = null;
        $capturedUrl = null;
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$capturedMethod, &$capturedUrl) {
            $capturedMethod = $method;
            $capturedUrl = $url;
            return new MockResponse(self::statusResponse('11', '00'));
        });

        $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), transportNumber: 'DR0639135725M')
        );

        $this->assertSame('GET', $capturedMethod);
        $this->assertStringEndsWith('/parcelStatuses/current/idParcel/DR0639135725M', $capturedUrl);
    }

    public function testGetParcelStatus_statusId21_returnsInTransit(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(self::statusResponse('21', '00')));

        $result = $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'))
        );

        $this->assertSame(ParcelDeliveryStateEnum::IN_TRANSIT, $result->state);
        $this->assertFalse($result->state->isFinal());
    }

    public function testGetParcelStatus_statusId51ReasonId20_returnsReadyForPickup(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(self::statusResponse('51', '20')));

        $result = $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'))
        );

        $this->assertSame(ParcelDeliveryStateEnum::READY_FOR_PICKUP, $result->state);
        $this->assertFalse($result->state->isFinal());
    }

    public function testGetParcelStatus_statusId91_returnsDelivered(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(self::statusResponse('91', '11')));

        $result = $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'))
        );

        $this->assertSame(ParcelDeliveryStateEnum::DELIVERED, $result->state);
        $this->assertTrue($result->state->isFinal());
    }

    public function testGetParcelStatus_statusIdP3_returnsNotPickedUp(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(self::statusResponse('P3', '93')));

        $result = $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'))
        );

        $this->assertSame(ParcelDeliveryStateEnum::NOT_PICKED_UP, $result->state);
        $this->assertTrue($result->state->isFinal());
    }

    public function testGetParcelStatus_unmappedCode_fallsBackToUnknown(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(self::statusResponse('999')));

        $result = $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'))
        );

        $this->assertSame(ParcelDeliveryStateEnum::UNKNOWN, $result->state);
        $this->assertFalse($result->state->isFinal());
    }

    public function testSupports_whenEnabled_returnsTrueForDoRukyOnly(): void
    {
        $service = $this->makeService(new MockHttpClient(), enabled: true);

        $this->assertTrue($service->supports(TransportationAPI::CP_DO_RUKY));
        $this->assertFalse($service->supports(TransportationAPI::CP_BALIKOVNA));
    }

    public function testSupports_whenDisabled_returnsFalse(): void
    {
        $service = $this->makeService(new MockHttpClient(), enabled: false);

        $this->assertFalse($service->supports(TransportationAPI::CP_DO_RUKY));
    }

    public function testSupports_neverMatchesOtherCarrier(): void
    {
        $service = $this->makeService(new MockHttpClient(), enabled: true);

        $this->assertFalse($service->supports(TransportationAPI::DPD));
        $this->assertFalse($service->supports(TransportationAPI::PACKETA));
    }

    // A 4xx (other than 408/429) means the request itself is rejected - retrying it
    // unchanged cannot succeed, so it must be classified as permanent, not transient.
    public function testGetParcelStatus_httpStatus400_throwsPermanentException(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(json_encode(['error' => 'bad request']), ['http_code' => 400]));

        $this->expectException(PermanentParcelException::class);

        $this->makeService($httpClient)->getParcelStatus(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'))
        );
    }

    public function testGetParcelStatus_noTransportNumber_throwsPermanentException(): void
    {
        $this->expectException(PermanentParcelException::class);

        $this->makeService(new MockHttpClient())->getParcelStatus(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), transportNumber: '')
        );
    }

    public function testSupportsStatusPolling_withTransportNumber_returnsTrue(): void
    {
        $service = $this->makeService(new MockHttpClient());

        $this->assertTrue($service->supportsStatusPolling(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'))
        ));
    }

    public function testSupportsStatusPolling_withoutTransportNumber_returnsFalse(): void
    {
        $service = $this->makeService(new MockHttpClient());

        $this->assertFalse($service->supportsStatusPolling(
            $this->makePurchase($this->makeTransportation('c2VjcmV0'), transportNumber: '')
        ));
    }
}

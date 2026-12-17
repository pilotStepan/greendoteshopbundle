<?php

namespace Greendot\EshopBundle\Tests\Functional\Api;

use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\Tests\App\ApiTestCase;
use Greendot\EshopBundle\Tests\App\Factory\BranchFactory;
use Greendot\EshopBundle\Tests\App\Factory\ClientDiscountFactory;
use Greendot\EshopBundle\Tests\App\Factory\ClientFactory;
use Greendot\EshopBundle\Tests\App\Factory\PaymentTypeFactory;
use Greendot\EshopBundle\Tests\App\Factory\PurchaseFactory;
use Greendot\EshopBundle\Tests\App\Factory\TransportationFactory;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * PATCH /purchases/session is open to anyone with a cart, so it may change only what a shopper chooses there.
 */
class PurchaseSessionWriteTest extends ApiTestCase
{
    public function testShopperCannotOverwriteAdditionalInfo(): void
    {
        $purchase = $this->createCart();
        $purchase->setShipmentId('carrier-shipment');
        $this->getEntityManager()->flush();

        $this->patchCart(['additionalInfo' => ['shipment_id' => 'forged']]);

        self::assertSame('carrier-shipment', $this->reload($purchase)->getShipmentId());
    }

    /** @dataProvider internalFields */
    public function testShopperCannotChangeInternalFields(string $field, mixed $value, string $column): void
    {
        $purchase = $this->createCart();
        $before = $this->column($purchase, $column);

        $this->patchCart([$field => $value]);

        self::assertSame($before, $this->column($purchase, $column));
    }

    public static function internalFields(): iterable
    {
        yield 'state' => ['state', 'paid', 'state'];
        yield 'invoice number' => ['invoice_number', 'FORGED-1', 'invoice_number'];
        yield 'tracking number' => ['transport_number', 'FORGED-1', 'transport_number'];
        yield 'invoice date' => ['date_invoiced', '2020-01-01T00:00:00+00:00', 'date_invoiced'];
        yield 'stock export flag' => ['is_exported_stock', true, 'is_exported_stock'];
    }

    public function testShopperCannotAssignAnotherClient(): void
    {
        $purchase = $this->createCart();
        $client = ClientFactory::createOne();

        $this->patchCart(['client' => '/clients/' . $client->getId()]);

        self::assertNull($this->column($purchase, 'client_id'));
    }

    public function testShopperCannotEditTheTransportationItself(): void
    {
        $this->createCart();
        $transportation = TransportationFactory::createOne(['name' => 'Carrier']);

        $this->patchCart(['Transportation' => ['id' => '/transportations/' . $transportation->getId(), 'name' => 'Forged']]);

        self::assertSame('Carrier', $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT name FROM transportation WHERE id = ?',
            [$transportation->getId()],
        ));
    }

    public function testShopperCanChooseAndClearTransportationPaymentAndBranch(): void
    {
        $this->client->disableReboot(); // a reboot between requests would lose the test's transaction
        $purchase = $this->createCart();
        $transportation = TransportationFactory::createOne();
        $paymentType = PaymentTypeFactory::createOne();
        $transportation->addPaymentType($paymentType->object());
        $this->getEntityManager()->flush();
        // Two, because a transportation's only branch is selected automatically
        [, $branch] = BranchFactory::createMany(2, ['transportation' => $transportation]);
        $this->getEntityManager()->clear();

        $this->patchCart(['Transportation' => '/transportations/' . $transportation->getId()]);
        $this->patchCart(['PaymentType' => '/payment_types/' . $paymentType->getId()]);
        $this->patchCart(['branch' => '/branches/' . $branch->getId()]);

        self::assertResponseIsSuccessful();
        self::assertEquals($transportation->getId(), $this->column($purchase, 'transportation_id'));
        self::assertEquals($paymentType->getId(), $this->column($purchase, 'payment_type_id'));
        self::assertEquals($branch->getId(), $this->column($purchase, 'branch_id'));

        $this->patchCart(['branch' => null]);
        $this->patchCart(['PaymentType' => null]);
        $this->patchCart(['Transportation' => null]);

        self::assertResponseIsSuccessful();
        self::assertNull($this->column($purchase, 'transportation_id'));
        self::assertNull($this->column($purchase, 'payment_type_id'));
        self::assertNull($this->column($purchase, 'branch_id'));
    }

    public function testShopperCanApplyAndRemoveADiscountCode(): void
    {
        $this->client->disableReboot(); // a reboot between requests would lose the test's transaction
        $purchase = $this->createCart();
        $discount = ClientDiscountFactory::createOne();

        $this->patchCart(['clientDiscount' => '/client_discounts/' . $discount->getHash()]);

        self::assertResponseIsSuccessful();
        self::assertEquals($discount->getId(), $this->column($purchase, 'client_discount_id'));

        $this->patchCart(['clientDiscount' => null]);

        self::assertNull($this->column($purchase, 'client_discount_id'));
    }

    private function createCart(): Purchase
    {
        $purchase = PurchaseFactory::createOne(['client' => null])->object();

        $session = self::getContainer()->get('session.factory')->createSession();
        $session->set('purchase', $purchase->getId());
        $session->save();
        $this->client->getCookieJar()->set(new Cookie($session->getName(), $session->getId()));

        return $purchase;
    }

    private function patchCart(array $data): Response
    {
        $this->client->request('PATCH', '/purchases/session', [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/merge-patch+json',
        ], json_encode($data));

        return $this->client->getResponse();
    }

    private function column(Purchase $purchase, string $column): mixed
    {
        return $this->getEntityManager()->getConnection()->fetchOne(
            "SELECT `$column` FROM purchase WHERE id = ?",
            [$purchase->getId()],
        );
    }

    private function reload(Purchase $purchase): Purchase
    {
        $this->getEntityManager()->clear();

        return $this->getEntityManager()->find(Purchase::class, $purchase->getId());
    }
}

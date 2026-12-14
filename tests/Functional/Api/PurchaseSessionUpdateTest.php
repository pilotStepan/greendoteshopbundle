<?php

namespace Greendot\EshopBundle\Tests\Functional\Api;

use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\Entity\Project\PurchaseDiscussion;
use Greendot\EshopBundle\Tests\App\ApiTestCase;
use Greendot\EshopBundle\Tests\App\Factory\PurchaseFactory;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * PATCH /purchases/session/update saves checkout data (client, address, notes) step by step, before checkout.
 */
class PurchaseSessionUpdateTest extends ApiTestCase
{
    public function testPartialUpdateSavesClientAddressAndNotesOfTheSessionPurchase(): void
    {
        // two requests: a rebooted kernel would open a new connection that cannot see this test's transaction
        $this->client->disableReboot();
        $purchase = PurchaseFactory::createOne();
        $this->putPurchaseInSession($purchase->getId());

        $this->patch([
            'partial' => true,
            'client' => ['name' => 'Jana', 'surname' => 'Nováková', 'phone' => '777123456', 'mail' => 'jana@example.com'],
            'address' => ['street' => 'Dlouhá 1'],
            'notes' => ['Zvonit dvakrát'],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        $this->patch(['partial' => true, 'address' => ['city' => 'Praha']]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        $em = $this->getEntityManager();
        $em->clear();
        $saved = $em->find(Purchase::class, $purchase->getId());

        $this->assertTrue($saved->getClient()->isIsAnonymous());
        $this->assertSame('Jana', $saved->getClient()->getName());
        $this->assertSame('jana@example.com', $saved->getClient()->getMail());
        // the second step adds to the address of the first one
        $this->assertSame('Dlouhá 1', $saved->getPurchaseAddress()->getStreet());
        $this->assertSame('Praha', $saved->getPurchaseAddress()->getCity());
        $this->assertSame(
            ['Zvonit dvakrát'],
            array_map(static fn(PurchaseDiscussion $d) => $d->getContent(), $saved->getPurchaseDiscussions()->toArray()),
        );
    }

    public function testFullUpdateRequiresTheWholeAddress(): void
    {
        $purchase = PurchaseFactory::createOne();
        $this->putPurchaseInSession($purchase->getId());

        $this->patch(['address' => ['street' => 'Dlouhá 1']]);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->getEntityManager()->clear();
        $this->assertNull($this->getEntityManager()->find(Purchase::class, $purchase->getId())->getPurchaseAddress());
    }

    public function testWithoutSessionPurchaseItIsRejected(): void
    {
        $this->patch(['partial' => true, 'notes' => ['Zvonit dvakrát']]);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertSame(['errors' => ['Košík nenalezen']], json_decode($this->client->getResponse()->getContent(), true));
    }

    /** @param array<string, mixed> $body */
    private function patch(array $body): void
    {
        $this->client->request(
            'PATCH',
            '/purchases/session/update',
            [], [],
            ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/merge-patch+json'],
            json_encode($body),
        );
    }

    private function putPurchaseInSession(int $purchaseId): void
    {
        $session = self::getContainer()->get('session.factory')->createSession();
        $session->set('purchase', $purchaseId);
        $session->save();

        $this->client->getCookieJar()->set(new Cookie($session->getName(), $session->getId()));
    }
}

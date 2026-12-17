<?php

namespace Greendot\EshopBundle\Tests\Functional\Api;

use Greendot\EshopBundle\Entity\Project\PaymentType;
use Greendot\EshopBundle\Entity\Project\TransportationGroup;
use Greendot\EshopBundle\Tests\App\ApiTestCase;
use Greendot\EshopBundle\Tests\App\Factory\PaymentTypeFactory;
use Greendot\EshopBundle\Tests\App\Factory\TransportationFactory;
use Symfony\Component\HttpFoundation\Response;

class TransportationGroupApiTest extends ApiTestCase
{
    public function testExistingGroupIsReturned(): void
    {
        $group = (new TransportationGroup())->setName('Courier')->setCountry('cz');
        $this->getEntityManager()->persist($group);
        $this->getEntityManager()->flush();

        $this->client->request('GET', '/transportation_groups/' . $group->getId(), [], [], ['HTTP_ACCEPT' => 'application/json']);

        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
        $this->assertSame('Courier', json_decode((string) $this->client->getResponse()->getContent(), true)['name']);
    }

    public function testCarriersListTheIdsOfTheirPaymentTypes(): void
    {
        [$card, $transfer, $other] = PaymentTypeFactory::createMany(3);
        $group = (new TransportationGroup())->setName('Courier')->setCountry('cz');
        $this->getEntityManager()->persist($group);
        foreach ([[$transfer, $card], [$other], []] as $paymentTypes) {
            $transportation = TransportationFactory::createOne()->object();
            foreach ($paymentTypes as $paymentType) {
                $transportation->addPaymentType($paymentType->object());
            }
            $transportation->addGroup($group);
        }
        $this->getEntityManager()->flush();
        $this->getEntityManager()->clear();
        $expected = [[$card->getId(), $transfer->getId()], [$other->getId()], []];

        $this->client->disableReboot(); // a reboot between requests would lose the test's transaction
        $this->client->request('GET', '/transportation_groups', [], [], ['HTTP_ACCEPT' => 'application/json']);
        $groups = json_decode((string) $this->client->getResponse()->getContent(), true);

        self::assertSame($expected, array_column($groups[0]['transportations'], 'paymentTypeIds'));
        self::assertSame(
            [],
            $this->getEntityManager()->getUnitOfWork()->getIdentityMap()[PaymentType::class] ?? [],
            'Every loaded payment type prices the cart',
        );

        $this->client->request('GET', '/transportation_groups/' . $group->getId(), [], [], ['HTTP_ACCEPT' => 'application/json']);
        $item = json_decode((string) $this->client->getResponse()->getContent(), true);

        self::assertSame($expected, array_column($item['transportations'], 'paymentTypeIds'));
    }

    public function testMissingGroupIsNotFound(): void
    {
        $this->client->request('GET', '/transportation_groups/999999', [], [], ['HTTP_ACCEPT' => 'application/json']);

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }
}

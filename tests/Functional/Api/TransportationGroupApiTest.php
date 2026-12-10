<?php

namespace Greendot\EshopBundle\Tests\Functional\Api;

use Greendot\EshopBundle\Entity\Project\TransportationGroup;
use Greendot\EshopBundle\Tests\App\ApiTestCase;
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

    public function testMissingGroupIsNotFound(): void
    {
        $this->client->request('GET', '/transportation_groups/999999', [], [], ['HTTP_ACCEPT' => 'application/json']);

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }
}

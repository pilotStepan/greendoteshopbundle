<?php

namespace Greendot\EshopBundle\Tests\Functional\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Greendot\EshopBundle\Migrations\Version20261211230000;
use Greendot\EshopBundle\Tests\App\ApiTestCase;
use Greendot\EshopBundle\Tests\App\Factory\ClientFactory;
use Psr\Log\NullLogger;

/**
 * Checkout used to save a logged-in client's address without the primary flag, one more copy per order.
 * The migration marks the newest copy primary for every client that has none.
 */
final class ClientAddressPrimaryMigrationTest extends ApiTestCase
{
    public function testNewestAddressBecomesPrimaryWhenTheClientHasNone(): void
    {
        $clientId = ClientFactory::createOne()->getId();
        $oldest = $this->insertAddress($clientId, false);
        $middle = $this->insertAddress($clientId, false);
        $newest = $this->insertAddress($clientId, false);

        $this->migrate();

        self::assertSame([$oldest => 0, $middle => 0, $newest => 1], $this->primaryFlags($clientId));
    }

    public function testAddressesWithAnUnsetFlagAreFixedToo(): void
    {
        $clientId = ClientFactory::createOne()->getId();
        $older = $this->insertAddress($clientId, null);
        $newer = $this->insertAddress($clientId, null);

        $this->migrate();

        self::assertSame([$older => null, $newer => 1], $this->primaryFlags($clientId));
    }

    public function testClientWithAPrimaryAddressIsLeftAlone(): void
    {
        $clientId = ClientFactory::createOne()->getId();
        $primary = $this->insertAddress($clientId, true);
        $newer = $this->insertAddress($clientId, false);

        $this->migrate();

        self::assertSame([$primary => 1, $newer => 0], $this->primaryFlags($clientId));
    }

    public function testSecondRunChangesNothing(): void
    {
        $clientId = ClientFactory::createOne()->getId();
        $older = $this->insertAddress($clientId, false);
        $newer = $this->insertAddress($clientId, false);

        $this->migrate();
        $this->migrate();

        self::assertSame([$older => 0, $newer => 1], $this->primaryFlags($clientId));
    }

    private function migrate(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $migration = new Version20261211230000($connection, new NullLogger());
        $migration->up(new Schema());

        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }

    /**
     * Raw SQL on purpose: persisting through the ORM runs ClientAddress::autoSetPrimary(), which would hide the
     * broken state the migration repairs.
     */
    private function insertAddress(int $clientId, ?bool $isPrimary): int
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->insert('address', [
            'type' => 'client',
            'client_id' => $clientId,
            'is_primary' => $isPrimary === null ? null : (int) $isPrimary,
            'street' => 'Dlouhá 1',
            'date_created' => '2026-01-01 00:00:00',
        ]);

        return (int) $connection->lastInsertId();
    }

    /**
     * @return array<int, int|null> address id => is_primary
     */
    private function primaryFlags(int $clientId): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllKeyValue(
            'SELECT id, is_primary FROM address WHERE client_id = ? ORDER BY id',
            [$clientId],
        );

        return array_map(static fn ($flag) => $flag === null ? null : (int) $flag, $rows);
    }
}

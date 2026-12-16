<?php

namespace Greendot\EshopBundle\Tests\Functional\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\Tools\SchemaTool;
use Greendot\EshopBundle\Migrations\Version20261216120000;
use Greendot\EshopBundle\Tests\App\ApiTestCase;
use Psr\Log\NullLogger;

/**
 * BundleMigrationsTest runs on tables the mapping already created, so it can't tell whether this migration creates them right.
 */
final class OpeningHoursMigrationTest extends ApiTestCase
{
    protected function rollsBackAfterEachTest(): bool
    {
        return false;
    }

    public function testCreatesTheMappedTablesFromScratch(): void
    {
        $this->migrate('down');
        $this->migrate('up');

        $em = $this->getEntityManager();
        $sql = (new SchemaTool($em))->getUpdateSchemaSql($em->getMetadataFactory()->getAllMetadata());

        self::assertSame([], array_values(array_filter(
            $sql,
            static fn (string $query): bool => str_contains($query, 'opening_hours') && !str_contains($query, 'RENAME INDEX'),
        )));
    }

    private function migrate(string $direction): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $migration = new Version20261216120000($connection, new NullLogger());
        $direction === 'up' ? $migration->up(new Schema()) : $migration->down(new Schema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }
}

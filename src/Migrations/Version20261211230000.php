<?php

declare(strict_types=1);

namespace Greendot\EshopBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'address: mark the newest client address primary for clients that have no primary address';
    }

    public function up(Schema $schema): void
    {
        // Checkout saved a logged-in client's address without the primary flag, so getPrimaryAddress() found
        // nothing and every order added another copy. The newest copy holds what the client entered last.
        // Only clients without a primary address match, so a second run changes nothing. is_primary is
        // nullable, hence the COALESCE: SUM() over NULLs is NULL, not 0.
        $this->addSql("UPDATE `address` a
            JOIN (
                SELECT `client_id`, MAX(`id`) AS `id`
                FROM `address`
                WHERE `type` = 'client' AND `client_id` IS NOT NULL
                GROUP BY `client_id`
                HAVING COALESCE(SUM(`is_primary` = 1), 0) = 0
            ) newest ON newest.`id` = a.`id`
            SET a.`is_primary` = 1");
    }

    public function isTransactional(): bool
    {
        return false;
    }
}

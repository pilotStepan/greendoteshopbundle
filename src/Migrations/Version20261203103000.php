<?php

declare(strict_types=1);

namespace Greendot\EshopBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203103000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'producer.link: optional producer URL';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `producer` ADD COLUMN IF NOT EXISTS `link` VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `producer` DROP COLUMN IF EXISTS `link`');
    }

    public function isTransactional(): bool
    {
        return false; // MariaDB commits DDL implicitly
    }
}

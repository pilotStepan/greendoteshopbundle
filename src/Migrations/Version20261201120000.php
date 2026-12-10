<?php

declare(strict_types=1);

namespace Greendot\EshopBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'upload_group.name: translatable section name (attachment sections)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `upload_group` ADD COLUMN IF NOT EXISTS `name` VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `upload_group` DROP COLUMN IF EXISTS `name`');
    }

    public function isTransactional(): bool
    {
        return false; // MariaDB commits DDL implicitly
    }
}

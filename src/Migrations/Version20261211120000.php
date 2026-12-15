<?php

declare(strict_types=1);

namespace Greendot\EshopBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ext_log_entries.user_display_name: name of the author at the time of the change';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `ext_log_entries` ADD COLUMN IF NOT EXISTS `user_display_name` VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `ext_log_entries` DROP COLUMN IF EXISTS `user_display_name`');
    }

    public function isTransactional(): bool
    {
        return false; // MariaDB commits DDL implicitly
    }
}

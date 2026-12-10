<?php

declare(strict_types=1);

namespace Greendot\EshopBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'additional_purchase_cost: extra purchase costs priced through handling_price and linked to purchases; client.additional_information';
    }

    public function up(Schema $schema): void
    {
        // name and description are Gedmo-translatable: other locales live in ext_translations
        $this->addSql('CREATE TABLE IF NOT EXISTS `additional_purchase_cost` (
            `id` INT AUTO_INCREMENT NOT NULL,
            `name` VARCHAR(255) NOT NULL,
            `description` VARCHAR(255) DEFAULT NULL,
            PRIMARY KEY (`id`)
        ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');

        // nullable: existing prices belong to a transportation or a payment type, not to an additional cost
        $this->addSql('ALTER TABLE `handling_price` ADD COLUMN IF NOT EXISTS `additional_purchase_cost_id` INT DEFAULT NULL');
        $this->addSql('CREATE INDEX IF NOT EXISTS `IDX_DD6DCDAAA2D7CA76` ON `handling_price` (`additional_purchase_cost_id`)');
        $this->addSql('ALTER TABLE `handling_price` ADD CONSTRAINT `FK_DD6DCDAAA2D7CA76`
            FOREIGN KEY IF NOT EXISTS (`additional_purchase_cost_id`) REFERENCES `additional_purchase_cost` (`id`)');

        $this->addSql('CREATE TABLE IF NOT EXISTS `purchase_additional_purchase_cost` (
            `purchase_id` INT NOT NULL,
            `additional_purchase_cost_id` INT NOT NULL,
            INDEX `IDX_A64CBBE3558FBEB9` (`purchase_id`),
            INDEX `IDX_A64CBBE3A2D7CA76` (`additional_purchase_cost_id`),
            PRIMARY KEY (`purchase_id`, `additional_purchase_cost_id`),
            CONSTRAINT `FK_A64CBBE3558FBEB9` FOREIGN KEY (`purchase_id`) REFERENCES `purchase` (`id`) ON DELETE CASCADE,
            CONSTRAINT `FK_A64CBBE3A2D7CA76` FOREIGN KEY (`additional_purchase_cost_id`) REFERENCES `additional_purchase_cost` (`id`) ON DELETE CASCADE
        ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');

        $this->addSql('ALTER TABLE `client` ADD COLUMN IF NOT EXISTS `additional_information` JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `client` DROP COLUMN IF EXISTS `additional_information`');
        $this->addSql('DROP TABLE IF EXISTS `purchase_additional_purchase_cost`');
        $this->addSql('ALTER TABLE `handling_price` DROP FOREIGN KEY IF EXISTS `FK_DD6DCDAAA2D7CA76`');
        $this->addSql('DROP INDEX IF EXISTS `IDX_DD6DCDAAA2D7CA76` ON `handling_price`');
        $this->addSql('ALTER TABLE `handling_price` DROP COLUMN IF EXISTS `additional_purchase_cost_id`');
        $this->addSql('DROP TABLE IF EXISTS `additional_purchase_cost`');
    }

    public function isTransactional(): bool
    {
        return false; // MariaDB commits DDL implicitly
    }
}

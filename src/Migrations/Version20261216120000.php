<?php

declare(strict_types=1);

namespace Greendot\EshopBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'opening_hours_*: usual hours, planned changes and exceptions of a category; category_type.has_opening_hours';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS opening_hours_version (
              id INT AUTO_INCREMENT NOT NULL, category_id INT NOT NULL, valid_from DATE NOT NULL, note VARCHAR(255) DEFAULT NULL,
              UNIQUE INDEX uniq_opening_hours_version (category_id, valid_from), PRIMARY KEY (id),
              CONSTRAINT fk_opening_hours_version_category FOREIGN KEY (category_id) REFERENCES p_category (id) ON DELETE CASCADE
            ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS opening_hours_exception (
              id INT AUTO_INCREMENT NOT NULL, name VARCHAR(255) NOT NULL, repeat_type VARCHAR(32) NOT NULL, start_date DATE NOT NULL,
              length_days SMALLINT NOT NULL, every_months SMALLINT DEFAULT NULL, week_ordinal SMALLINT DEFAULT NULL,
              weekday SMALLINT DEFAULT NULL, easter_offset SMALLINT DEFAULT NULL, PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS opening_hours_interval (
              id INT AUTO_INCREMENT NOT NULL, version_id INT DEFAULT NULL, exception_id INT DEFAULT NULL, weekday SMALLINT DEFAULT NULL,
              starts_at TIME DEFAULT NULL, ends_at TIME DEFAULT NULL, is_closed TINYINT(1) DEFAULT 0 NOT NULL, note VARCHAR(255) DEFAULT NULL,
              INDEX idx_opening_hours_interval_version (version_id), INDEX idx_opening_hours_interval_exception (exception_id), PRIMARY KEY (id),
              CONSTRAINT fk_opening_hours_interval_version FOREIGN KEY (version_id) REFERENCES opening_hours_version (id) ON DELETE CASCADE,
              CONSTRAINT fk_opening_hours_interval_exception FOREIGN KEY (exception_id) REFERENCES opening_hours_exception (id) ON DELETE CASCADE
            ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS opening_hours_exception_category (
              exception_id INT NOT NULL, category_id INT NOT NULL,
              INDEX idx_opening_hours_exception_category (category_id), PRIMARY KEY (exception_id, category_id),
              CONSTRAINT fk_opening_hours_exc_cat_exception FOREIGN KEY (exception_id) REFERENCES opening_hours_exception (id) ON DELETE CASCADE,
              CONSTRAINT fk_opening_hours_exc_cat_category FOREIGN KEY (category_id) REFERENCES p_category (id) ON DELETE CASCADE
            ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE category_type ADD COLUMN IF NOT EXISTS has_opening_hours TINYINT(1) DEFAULT 0 NOT NULL
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE category_type DROP COLUMN IF EXISTS has_opening_hours');
        $this->addSql('DROP TABLE IF EXISTS opening_hours_exception_category');
        $this->addSql('DROP TABLE IF EXISTS opening_hours_interval');
        $this->addSql('DROP TABLE IF EXISTS opening_hours_exception');
        $this->addSql('DROP TABLE IF EXISTS opening_hours_version');
    }

    public function isTransactional(): bool
    {
        return false; // MariaDB commits DDL implicitly
    }
}

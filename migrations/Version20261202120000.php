<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Облік джерел (app.source_stats): денні лічильники переходів за видом, джерелом і сторінкою. Нова таблиця — наявні не зачеплено.
 */
final class Version20261202120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'service_source_day: облік джерел (денні лічильники)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE service_source_day (id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL, day DATE NOT NULL, kind VARCHAR(8) NOT NULL, source VARCHAR(64) NOT NULL, path VARCHAR(191) NOT NULL COLLATE `utf8mb4_bin`, hits INT UNSIGNED DEFAULT 1 NOT NULL, site_id INT NOT NULL, INDEX IDX_22051565F6BD1646 (site_id), INDEX idx_service_source_day_day (site_id, day), UNIQUE INDEX uniq_service_source_day (site_id, day, kind, source, path), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE service_source_day ADD CONSTRAINT FK_22051565F6BD1646 FOREIGN KEY (site_id) REFERENCES service_site (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE service_source_day');
    }
}

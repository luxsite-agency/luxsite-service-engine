<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Зв'язки між записами за описом пака (app.relations): service_relation. Порожня таблиця нічого не змінює.
 */
final class Version20261211100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'service_relation (app.relations)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE service_relation (id INT AUTO_INCREMENT NOT NULL, from_type VARCHAR(16) NOT NULL, from_id INT NOT NULL, rel_key VARCHAR(40) NOT NULL, to_type VARCHAR(16) NOT NULL, to_id INT NOT NULL, position SMALLINT DEFAULT 0 NOT NULL, is_primary TINYINT DEFAULT 0 NOT NULL, INDEX idx_service_relation_to (to_type, to_id, rel_key), UNIQUE INDEX uniq_service_relation (from_type, from_id, rel_key, to_type, to_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE service_relation');
    }
}

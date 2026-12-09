<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Батьківська послуга (service_item.parent_id): адреса дочірньої наслідує шлях батьківської. Нова колонка NULL —
 * наявні послуги лишаються верхнього рівня, адреси не змінюються.
 */
final class Version20261209100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'service_item.parent_id: дочірні послуги з адресою через батьківську';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE service_item ADD parent_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE service_item ADD CONSTRAINT FK_D15891F2727ACA70 FOREIGN KEY (parent_id) REFERENCES service_item (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_D15891F2727ACA70 ON service_item (parent_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE service_item DROP FOREIGN KEY FK_D15891F2727ACA70');
        $this->addSql('DROP INDEX IDX_D15891F2727ACA70 ON service_item');
        $this->addSql('ALTER TABLE service_item DROP parent_id');
    }
}

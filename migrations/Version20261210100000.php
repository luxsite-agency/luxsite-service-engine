<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Додаткові поля (app.custom_fields) для робіт/кейсів (work) і майстрів команди (member): JSON-колонка extra, як у item/post/category/page.
 */
final class Version20261210100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'service_work.extra, service_team_member.extra';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE service_work ADD extra JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE service_team_member ADD extra JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE service_work DROP extra');
        $this->addSql('ALTER TABLE service_team_member DROP extra');
    }
}

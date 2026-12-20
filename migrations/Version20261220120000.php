<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Захист форм на сателітах (20.12.2026): заявка, яку LeadSpamGuard визнав спамом, зберігається з причиною.
 */
final class Version20261220120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'service_lead.spam_reason';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE service_lead ADD spam_reason VARCHAR(120) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE service_lead DROP spam_reason');
    }
}

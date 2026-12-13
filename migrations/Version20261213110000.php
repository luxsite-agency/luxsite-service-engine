<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'service_city.apex_index_paths: шляхи теки міста для індексації';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE service_city ADD apex_index_paths TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE service_city DROP apex_index_paths');
    }
}

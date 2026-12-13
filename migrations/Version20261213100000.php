<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'service_city.apex_path: місто-розділ на основному домені';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE service_city ADD apex_path VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE service_city DROP apex_path');
    }
}

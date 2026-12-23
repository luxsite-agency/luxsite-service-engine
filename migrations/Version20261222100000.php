<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222100000 extends AbstractMigration
{
    private const H1 = ['service_category', 'service_item', 'service_post'];
    private const NOINDEX = ['service_post', 'service_district'];

    public function getDescription(): string
    {
        return 'H1 по мовах (category, item, post) і noindex (post, district)';
    }

    public function up(Schema $schema): void
    {
        foreach (self::H1 as $t) {
            $this->addSql("ALTER TABLE $t ADD h1_uk VARCHAR(255) DEFAULT NULL, ADD h1_ru VARCHAR(255) DEFAULT NULL, ADD h1_en VARCHAR(255) DEFAULT NULL, ADD h1_es VARCHAR(255) DEFAULT NULL");
        }
        foreach (self::NOINDEX as $t) {
            $this->addSql("ALTER TABLE $t ADD noindex TINYINT(1) DEFAULT 0 NOT NULL");
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::H1 as $t) {
            $this->addSql("ALTER TABLE $t DROP h1_uk, DROP h1_ru, DROP h1_en, DROP h1_es");
        }
        foreach (self::NOINDEX as $t) {
            $this->addSql("ALTER TABLE $t DROP noindex");
        }
    }
}

<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217100000 extends AbstractMigration
{
    private const TABLES = ['service_work', 'service_team_member'];

    public function getDescription(): string
    {
        return 'service_work, service_team_member: slug по мовах, meta title/description, H1, noindex (публічна сторінка запису, app.entity_pages)';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TABLES as $t) {
            $this->addSql("ALTER TABLE $t ADD slug_uk VARCHAR(160) DEFAULT NULL, ADD slug_ru VARCHAR(160) DEFAULT NULL, ADD slug_en VARCHAR(160) DEFAULT NULL, ADD slug_es VARCHAR(160) DEFAULT NULL, "
                . 'ADD meta_title_uk VARCHAR(255) DEFAULT NULL, ADD meta_title_ru VARCHAR(255) DEFAULT NULL, ADD meta_title_en VARCHAR(255) DEFAULT NULL, ADD meta_title_es VARCHAR(255) DEFAULT NULL, '
                . 'ADD meta_desc_uk LONGTEXT DEFAULT NULL, ADD meta_desc_ru LONGTEXT DEFAULT NULL, ADD meta_desc_en LONGTEXT DEFAULT NULL, ADD meta_desc_es LONGTEXT DEFAULT NULL, '
                . 'ADD h1_uk VARCHAR(255) DEFAULT NULL, ADD h1_ru VARCHAR(255) DEFAULT NULL, ADD h1_en VARCHAR(255) DEFAULT NULL, ADD h1_es VARCHAR(255) DEFAULT NULL, '
                . 'ADD noindex TINYINT(1) DEFAULT 0 NOT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::TABLES as $t) {
            $this->addSql("ALTER TABLE $t DROP slug_uk, DROP slug_ru, DROP slug_en, DROP slug_es, DROP meta_title_uk, DROP meta_title_ru, DROP meta_title_en, DROP meta_title_es, "
                . 'DROP meta_desc_uk, DROP meta_desc_ru, DROP meta_desc_en, DROP meta_desc_es, DROP h1_uk, DROP h1_ru, DROP h1_en, DROP h1_es, DROP noindex');
        }
    }
}

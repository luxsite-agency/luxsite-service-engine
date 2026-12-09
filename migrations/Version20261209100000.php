<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Статті для NewsLight (09.12.2026): додаткові рубрики статті й лічильники переглядів по мовах.
 */
final class Version20261209100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'service_post_extra_categories, service_post.views_uk/ru/en';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE service_post_extra_categories (post_id INT NOT NULL, category_id INT NOT NULL, INDEX IDX_7A834CFF4B89032C (post_id), INDEX IDX_7A834CFF12469DE2 (category_id), PRIMARY KEY (post_id, category_id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE service_post ADD views_uk INT DEFAULT 0 NOT NULL, ADD views_ru INT DEFAULT 0 NOT NULL, ADD views_en INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE service_post_extra_categories ADD CONSTRAINT FK_7A834CFF4B89032C FOREIGN KEY (post_id) REFERENCES service_post (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE service_post_extra_categories ADD CONSTRAINT FK_7A834CFF12469DE2 FOREIGN KEY (category_id) REFERENCES service_post_category (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE service_post DROP views_uk, DROP views_ru, DROP views_en');
        $this->addSql('DROP TABLE service_post_extra_categories');
    }
}

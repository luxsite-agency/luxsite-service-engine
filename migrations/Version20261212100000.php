<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Розділи статей (app.post_sections): service_post.section — ключ розділу (news, blog…), null — типовий. Адитивно;
 * індекс (site_id, section) — для списків розділу, ім'я — як генерує Doctrine.
 */
final class Version20261212100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'service_post.section';
    }

    /** DDL у MySQL комітить неявно: без цього Doctrine попереджає «transaction is already committed» */
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE service_post ADD section VARCHAR(32) DEFAULT NULL');
        $this->addSql('CREATE INDEX IDX_94C9D861F6BD16462D737AEF ON service_post (site_id, section)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IDX_94C9D861F6BD16462D737AEF ON service_post');
        $this->addSql('ALTER TABLE service_post DROP section');
    }
}

<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Сторінки app.pages до трьох сегментів: слаг унікальний серед сторінок одного батька, а не на весь сайт
 * (/zakon/AK/ і /dylery/AK/). Адреси наявних сторінок не змінюються. Попередній реліз на новій схемі працює.
 * parent_id першим: індекс (site_id, parent_id, …) InnoDB узяв би для ключа site_id, і видалення сайту з деревом сторінок
 * падало б з 1452 (каскад ставить parent_id = NULL).
 * down() впаде, якщо на сайті вже є однакові слаги під різними батьками.
 */
final class Version20261207100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'service_page: унікальність слага за батьком';
    }

    public function up(Schema $schema): void
    {
        foreach ($this->locales($schema) as $l) {
            $this->addSql("CREATE UNIQUE INDEX uniq_svc_page_parent_slug_$l ON service_page (parent_id, site_id, slug_$l)");
            $this->addSql("CREATE INDEX idx_svc_page_site_slug_$l ON service_page (site_id, slug_$l)");
            $this->addSql("DROP INDEX uniq_svc_page_site_slug_$l ON service_page");
        }
    }

    public function down(Schema $schema): void
    {
        foreach ($this->locales($schema) as $l) {
            $this->addSql("CREATE UNIQUE INDEX uniq_svc_page_site_slug_$l ON service_page (site_id, slug_$l)");
            $this->addSql("DROP INDEX uniq_svc_page_parent_slug_$l ON service_page");
            $this->addSql("DROP INDEX idx_svc_page_site_slug_$l ON service_page");
        }
    }

    /** @return list<string> мови, колонки яких уже є в таблиці (набір мов рушія росте окремими міграціями) */
    private function locales(Schema $schema): array
    {
        $table = $schema->getTable('service_page');

        return array_values(array_filter(['uk', 'en', 'es', 'ru'], static fn (string $l): bool => $table->hasColumn('slug_' . $l)));
    }
}

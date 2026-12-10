<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Поля форми заявки (20.10.2026, у main — 10.12.2026): service_lead.details — додаткові поля (app.lead_fields паку),
 * consent_at — час згоди на обробку персональних даних (app.lead_consent). Обидві nullable: наявні заявки не змінюються.
 *
 * На інтеграційній гілці stage/lead-calc ця міграція була Version20261020120000 (дата раніша за міграції main). Сайт, що
 * жив на ній, колонки вже має — тоді крок нічого не робить і записується виконаним.
 */
final class Version20261210200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'service_lead: details (JSON, додаткові поля форми), consent_at (згода на обробку ПД)';
    }

    /** DDL у MySQL комітить неявно: без цього Doctrine попереджає «transaction is already committed» */
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // Без skipIf: SkipMigration не записує версію, і крок повторювався б на кожному деплої (як Version20261008010000)
        if ($schema->getTable('service_lead')->hasColumn('details')) {
            $this->write('пропуск: service_lead.details і consent_at уже є (Version20261020120000, stage/lead-calc)');

            return;
        }

        $this->addSql('ALTER TABLE service_lead ADD details JSON DEFAULT NULL, ADD consent_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE service_lead DROP details, DROP consent_at');
    }
}

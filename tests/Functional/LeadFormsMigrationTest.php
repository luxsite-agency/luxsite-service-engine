<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Міграції форм заявки (service_lead.details, consent_at — #3; spam_reason — #40) з версіями після наявних у main.
 * Сайт, що жив на інтеграційній гілці, ці колонки вже має (під старими версіями 20261020120000 і 20261108100000): нова
 * версія їх не додає вдруге, а записується виконаною — migrate не падає.
 */
final class LeadFormsMigrationTest extends KernelTestCase
{
    private const array VERSIONS = ['DoctrineMigrations\Version20261210100000', 'DoctrineMigrations\Version20261210100100'];

    public function testVersionsAfterMainAndSkippedWhenColumnsExist(): void
    {
        foreach (self::VERSIONS as $v) {
            self::assertTrue(class_exists($v), $v);
        }
        self::assertFalse(class_exists('DoctrineMigrations\Version20261020120000'), 'старі дати — до наявних у main міграцій');
        self::assertFalse(class_exists('DoctrineMigrations\Version20261108100000'));

        self::bootKernel();
        $db = static::getContainer()->get(Connection::class);
        $columns = static fn (): array => array_keys($db->createSchemaManager()->listTableColumns('service_lead'));
        foreach (['details', 'consent_at', 'spam_reason'] as $c) {
            self::assertContains($c, $columns());
        }

        // як на БД з інтеграційної гілки: колонки є, нових версій у журналі нема
        $db->executeStatement('DELETE FROM doctrine_migration_versions WHERE version IN (?, ?)', self::VERSIONS);
        $tester = new CommandTester((new Application(self::$kernel))->find('doctrine:migrations:migrate'));
        self::assertSame(0, $tester->execute(['--allow-no-migration' => true], ['interactive' => false]), $tester->getDisplay());
        self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions WHERE version IN (?, ?)', self::VERSIONS));
        foreach (['details', 'consent_at', 'spam_reason'] as $c) {
            self::assertContains($c, $columns());
        }
    }
}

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
    private const array VERSIONS = ['DoctrineMigrations\Version20261211150000', 'DoctrineMigrations\Version20261211150100'];

    public function testVersionsAfterMainAndSkippedWhenColumnsExist(): void
    {
        // класи міграцій composer не автозавантажує (Doctrine читає теку) — перевіряємо файли
        $dir = \dirname(__DIR__, 2) . '/migrations/';
        $all = array_map(static fn (string $f): string => basename($f, '.php'), glob($dir . 'Version*.php') ?: []);
        sort($all);
        foreach (self::VERSIONS as $v) {
            self::assertFileExists($dir . substr($v, \strlen('DoctrineMigrations\\')) . '.php');
        }
        // поспіль і після останньої міграції main на час злиття (Version20261211100000, #116); пізніші гілки — після них
        $at = (int) array_search('Version20261211150000', $all, true);
        self::assertSame(['Version20261211150000', 'Version20261211150100'], \array_slice($all, $at, 2), 'версії форм заявки — поспіль');
        self::assertSame('Version20261211100000', $all[$at - 1] ?? null, 'одразу після наявних у main');
        self::assertNotContains('Version20261020120000', $all, 'старі дати зі stage/lead-calc — до наявних у main міграцій');
        self::assertNotContains('Version20261108100000', $all);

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

        // старі версії зі stage/lead-calc лишаються в журналі сайту: doctor (migrations:up-to-date) через них не падає
        $old = ['DoctrineMigrations\Version20261020120000', 'DoctrineMigrations\Version20261108100000'];
        try {
            foreach ($old as $v) {
                $db->insert('doctrine_migration_versions', ['version' => $v, 'executed_at' => '2026-11-08 10:00:00', 'execution_time' => 1]);
            }
            $upToDate = new CommandTester((new Application(self::$kernel))->find('doctrine:migrations:up-to-date'));
            self::assertSame(0, $upToDate->execute([]), $upToDate->getDisplay());
        } finally {
            $db->executeStatement('DELETE FROM doctrine_migration_versions WHERE version IN (?, ?)', $old);
        }
    }
}

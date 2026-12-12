<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Command;

use App\ServiceSite\ExtraMediaStorage;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Файли додаткових полів (image, file, gallery) без посилання з жодного запису: замінений чи прибраний у формі файл, видалений
 * рядок галереї, видалений запис. Форма сама файлів не видаляє (помилка валідації не має губити файл), тож їх прибирає ця команда:
 * файли в public/media/service_extra, старші за добу, на які не посилається колонка extra жодного запису. Крон раз на добу.
 */
#[AsCommand(name: 'app:extra-media:prune', description: 'Додаткові поля: видалити файли в service_extra, на які не посилається жоден запис')]
final class ExtraMediaPruneCommand
{
    private const array TABLES = ['service_item', 'service_post', 'service_category', 'service_page', 'service_work', 'service_team_member'];

    public function __construct(
        private readonly Connection $db,
        private readonly ExtraMediaStorage $storage,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(name: 'dry-run', description: 'Лише показати, що буде видалено')] bool $dryRun = false,
    ): int {
        $json = '';
        foreach (self::TABLES as $table) {
            foreach ($this->db->fetchFirstColumn(sprintf('SELECT extra FROM %s WHERE extra IS NOT NULL', $table)) as $extra) {
                $json .= (string) $extra;
            }
        }
        // JSON екранує «/» як «\/», тож шукаємо за іменем файлу
        $orphans = array_filter($this->storage->files(86400), static fn (string $name): bool => !str_contains($json, $name));
        foreach ($orphans as $name) {
            if (!$dryRun) {
                $this->storage->remove(ExtraMediaStorage::PREFIX . $name);
            }
        }
        $io->success(sprintf('%s файлів без посилання: %d', $dryRun ? 'Було б видалено' : 'Видалено', \count($orphans)));

        return 0;
    }
}

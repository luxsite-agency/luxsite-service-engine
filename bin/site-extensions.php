#!/usr/bin/env php
<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

/*
 * Розширення паку в релізі — для bin/site doctor (не піднімає ядро: битий бандл не завадить звіту).
 *   php bin/site-extensions.php [<корінь релізу>]
 * Рядок на розширення: ext.<ім'я>=ref=<ref> sha=<sha12> bundle=<клас> loaded=yes|no. Файла розширень нема — порожньо.
 * Є vendor рушія — клас бандла справді завантажується (class_exists); нема — перевірка, що файл класу за PSR-4 його оголошує.
 */

use App\Extension\SiteExtensions;

require_once __DIR__ . '/../src/Extension/SiteExtensions.php';

$root = rtrim($argv[1] ?? dirname(__DIR__), '/');
$vendor = $root . '/vendor/autoload.php';
$deep = is_file($vendor) || is_file($vendor = dirname(__DIR__) . '/vendor/autoload.php');
if ($deep) {
    require_once $vendor;
}
try {
    $extensions = SiteExtensions::load($root . '/config/site/extensions.php', $root);
} catch (Throwable $e) {
    echo 'ext.error=' . preg_replace('/\s+/', ' ', $e->getMessage()) . "\n";
    exit(1);
}
foreach ($extensions?->report($deep) ?? [] as $e) {
    printf("ext.%s=ref=%s sha=%s bundle=%s loaded=%s\n", $e['name'], $e['ref'] !== '' ? $e['ref'] : '-', $e['sha'] !== '' ? substr($e['sha'], 0, 12) : '-', $e['bundle'], $e['loaded'] ? 'yes' : 'no');
}

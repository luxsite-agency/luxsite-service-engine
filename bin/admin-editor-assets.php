<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

/*
 * Файли візуального редактора адмінки: vendor/tinymce/tinymce → public/assets/tinymce (лише потрібні html-editor.js).
 * Запускає composer install/update (auto-scripts). TinyMCE - окрема програма під GPL-2.0-or-later, у репозиторії її нема.
 * Не public/bundles: assets:install прибирає звідти все, що не є бандлом.
 */
$root = dirname(__DIR__);
$from = $root . '/vendor/tinymce/tinymce';
$to = $root . '/public/assets/tinymce';
$files = [
    'tinymce.min.js', 'license.md', 'notices.txt', 'themes/silver/theme.min.js', 'models/dom/model.min.js', 'icons/default/icons.min.js',
    'skins/ui/oxide/skin.min.css', 'skins/ui/oxide/content.min.css', 'skins/ui/oxide-dark/skin.min.css', 'skins/ui/oxide-dark/content.min.css',
    'skins/content/default/content.min.css', 'skins/content/dark/content.min.css',
];
foreach (['lists', 'link', 'table', 'fullscreen', 'searchreplace', 'wordcount'] as $plugin) {
    $files[] = 'plugins/' . $plugin . '/plugin.min.js';
}

foreach ($files as $file) {
    $target = $to . '/' . $file;
    if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0755, true) && !is_dir(dirname($target))) {
        fwrite(\STDERR, "admin-editor-assets: не створено теку для $file\n");
        exit(1);
    }
    if (!copy($from . '/' . $file, $target)) {
        fwrite(\STDERR, "admin-editor-assets: не скопійовано $file\n");
        exit(1);
    }
}
echo 'admin-editor-assets: ' . count($files) . " файлів у public/assets/tinymce\n";

<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Розширення-фікстура (tests/Fixtures/extension-reports) у розкладці релізу, як її кладе bin/site deploy:
 * <root>/extensions/reports (без tests/ і README), <root>/config/site/extensions.php, <root>/config/site/extensions/reports.yaml.
 * Формат extensions.php — той самий, що генерує deploy (tests/site/run.sh звіряє його вивід через bin/site-extensions.php).
 */
final class ExtensionFixture
{
    public const string NAME = 'reports';
    public const string BUNDLE = 'Acme\\Reports\\ReportsBundle';
    public const string TITLE = 'Звіти CI';
    private const array PARTS = ['composer.json', 'src', 'templates', 'migrations', 'translations', 'config', 'LICENSE'];

    public static function source(): string
    {
        return \dirname(__DIR__) . '/Fixtures/extension-reports';
    }

    /**
     * @param string $root     корінь релізу (тека проєкту) або тимчасова тека тесту
     * @param bool   $relative шлях розширення відносно кореня (як у релізі) чи абсолютний (тимчасова тека)
     */
    public static function install(string $root, string $bundle = self::BUNDLE, bool $relative = false): void
    {
        self::remove($root);
        $dest = $root . '/extensions/' . self::NAME;
        foreach (self::PARTS as $part) {
            if (file_exists(self::source() . '/' . $part)) {
                self::copy(self::source() . '/' . $part, $dest . '/' . $part);
            }
        }
        @mkdir($root . '/config/site/extensions', 0775, true);
        file_put_contents($root . '/config/site/extensions/' . self::NAME . '.yaml', "reports:\n    title: '" . self::TITLE . "'\n");
        $entry = [
            'bundle' => $bundle,
            'path' => $relative ? 'extensions/' . self::NAME : $dest,
            'ref' => 'v1.0.0',
            'sha' => str_repeat('a', 40),
            'psr4' => ['Acme\\Reports\\' => ['src/']],
        ];
        file_put_contents($root . '/config/site/extensions.php', "<?php\n\nreturn " . var_export([self::NAME => $entry], true) . ";\n");
    }

    public static function remove(string $root): void
    {
        self::rmTree($root . '/extensions/' . self::NAME);
        @rmdir($root . '/extensions');
        @unlink($root . '/config/site/extensions/' . self::NAME . '.yaml');
        @rmdir($root . '/config/site/extensions');
        @unlink($root . '/config/site/extensions.php');
    }

    private static function copy(string $from, string $to): void
    {
        if (is_file($from)) {
            @mkdir(\dirname($to), 0775, true);
            copy($from, $to);

            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $f) {
            $target = $to . '/' . substr($f->getPathname(), \strlen($from) + 1);
            $f->isDir() ? @mkdir($target, 0775, true) : self::copy($f->getPathname(), $target);
        }
    }

    private static function rmTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}

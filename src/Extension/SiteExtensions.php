<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Extension;

use Symfony\Component\HttpKernel\Bundle\BundleInterface;

/**
 * Розширення паку (site.yaml → extensions): додаткові бандли сайту з окремих репо. bin/site deploy кладе код у
 * extensions/<ім'я>/ релізу й генерує config/site/extensions.php:
 *
 *     return ['reports' => ['bundle' => 'Acme\Reports\ReportsBundle', 'path' => 'extensions/reports',
 *                           'ref' => 'v1.2.0', 'sha' => '<40 hex>', 'psr4' => ['Acme\Reports\' => ['src/']]]];
 *
 * Тут — читання цього файла, автозавантаження за PSR-4 розширення (composer рушія про нього не знає), бандли, файли
 * маршрутів (config/routes.yaml|php розширення) і перевірка для doctor. Без залежностей поза PHP: bin/site-extensions.php
 * підключає клас без composer. Файла нема — load() повертає null, і ядро працює як без розширень.
 */
final class SiteExtensions
{
    /** @var array<string, true> уже зареєстровані автозавантажувачі (повторне завантаження ядра в тому ж процесі) */
    private static array $registered = [];

    /**
     * @param array<string, array{bundle: string, path: string, ref: string, sha: string, psr4: array<string, list<string>>}> $list
     */
    private function __construct(private readonly string $projectDir, private readonly array $list)
    {
    }

    public static function load(string $file, string $projectDir): ?self
    {
        if (!is_file($file)) {
            return null;
        }
        $data = require $file;
        if (!\is_array($data)) {
            throw new \LogicException(sprintf('%s: очікується масив розширень (генерує bin/site deploy).', $file));
        }
        $list = [];
        foreach ($data as $name => $e) {
            if (!\is_string($name) || !preg_match('/^[a-z][a-z0-9-]*$/', $name) || !\is_array($e) || !\is_string($e['bundle'] ?? null) || !\is_string($e['path'] ?? null)) {
                throw new \LogicException(sprintf('%s: запис розширення «%s» некоректний (ім\'я з латинської літери, потрібні bundle і path).', $file, (string) $name));
            }
            $psr4 = [];
            foreach ((array) ($e['psr4'] ?? []) as $prefix => $dirs) {
                $psr4[(string) $prefix] = array_values(array_map('strval', (array) $dirs));
            }
            $list[$name] = ['bundle' => $e['bundle'], 'path' => $e['path'], 'ref' => (string) ($e['ref'] ?? ''), 'sha' => (string) ($e['sha'] ?? ''), 'psr4' => $psr4];
        }

        return new self($projectDir, $list);
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->list);
    }

    /** Тека розширення: path з файла — відносно кореня релізу (абсолютний теж приймається) */
    public function dir(string $name): string
    {
        $path = $this->list[$name]['path'];

        return str_starts_with($path, '/') ? rtrim($path, '/') : $this->projectDir . '/' . trim($path, '/');
    }

    /** PSR-4 розширень (autoload.psr-4 їхніх composer.json) — у кінець черги: класи рушія й vendor розширення не перекриє */
    public function registerAutoload(): void
    {
        foreach ($this->list as $name => $e) {
            foreach ($e['psr4'] as $prefix => $dirs) {
                foreach ($dirs as $dir) {
                    $base = $this->dir($name) . '/' . trim($dir, '/');
                    $key = $prefix . '|' . $base;
                    if (isset(self::$registered[$key])) {
                        continue;
                    }
                    self::$registered[$key] = true;
                    spl_autoload_register(static function (string $class) use ($prefix, $base): void {
                        if (str_starts_with($class, $prefix)) {
                            $file = $base . '/' . str_replace('\\', '/', substr($class, \strlen($prefix))) . '.php';
                            if (is_file($file)) {
                                require $file;
                            }
                        }
                    });
                }
            }
        }
    }

    /** @return iterable<BundleInterface> */
    public function bundles(): iterable
    {
        $this->registerAutoload();
        foreach ($this->list as $name => $e) {
            $class = $e['bundle'];
            if (!class_exists($class) || !is_subclass_of($class, BundleInterface::class)) {
                throw new \LogicException(sprintf('Розширення «%s» (%s): бандл %s не знайдено в %s — перевірте bundle у site.yaml паку й PSR-4 його composer.json.', $name, $e['ref'], $class, $this->dir($name)));
            }
            yield new $class();
        }
    }

    /** @return list<string> config/routes.yaml (чи .php) розширень, що їх мають */
    public function routeFiles(): array
    {
        $files = [];
        foreach ($this->names() as $name) {
            foreach (['yaml', 'php'] as $ext) {
                if (is_file($file = $this->dir($name) . '/config/routes.' . $ext)) {
                    $files[] = $file;
                }
            }
        }

        return $files;
    }

    /**
     * Для doctor (bin/site-extensions.php): ім'я, ref, sha, клас бандла і чи він завантажується. $deep — справжній
     * class_exists (потрібен vendor рушія: бандл успадковує класи Symfony); інакше — файл класу за PSR-4 оголошує його.
     *
     * @return list<array{name: string, ref: string, sha: string, bundle: string, loaded: bool}>
     */
    public function report(bool $deep): array
    {
        $out = [];
        if ($deep) {
            $this->registerAutoload();
        }
        foreach ($this->list as $name => $e) {
            $loaded = $deep ? class_exists($e['bundle']) && is_subclass_of($e['bundle'], BundleInterface::class) : $this->declares($name, $e['bundle']);
            $out[] = ['name' => $name, 'ref' => $e['ref'], 'sha' => $e['sha'], 'bundle' => $e['bundle'], 'loaded' => $loaded];
        }

        return $out;
    }

    private function declares(string $name, string $class): bool
    {
        foreach ($this->list[$name]['psr4'] as $prefix => $dirs) {
            if (!str_starts_with($class, $prefix)) {
                continue;
            }
            foreach ($dirs as $dir) {
                $file = $this->dir($name) . '/' . trim($dir, '/') . '/' . str_replace('\\', '/', substr($class, \strlen($prefix))) . '.php';
                $pos = (int) strrpos($class, '\\');
                [$namespace, $short] = [substr($class, 0, $pos), substr($class, $pos + 1)];
                $source = is_file($file) ? (string) file_get_contents($file) : '';
                // повне ім'я: простір імен у файлі (не лише коротке ім'я класу)
                if (preg_match('/^\s*namespace\s+([A-Za-z0-9_\\\\]+)\s*[;{]/m', $source, $m) && trim($m[1], '\\') === $namespace
                    && preg_match('/^\s*(?:final\s+|abstract\s+|readonly\s+)*class\s+' . preg_quote($short, '/') . '\b/m', $source)) {
                    return true;
                }
            }
        }

        return false;
    }
}

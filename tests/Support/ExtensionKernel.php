<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;

/** Ядро з розширеннями з тимчасової теки (ExtensionFixture::install): $root задає тест; null — файла розширень нема. */
final class ExtensionKernel extends Kernel
{
    public static ?string $root = null;

    protected function extensionsFile(): string
    {
        return (self::$root ?? '/nonexistent') . '/config/site/extensions.php';
    }

    public function getCacheDir(): string
    {
        // за вмістом файла розширень: Symfony пам'ятає свіжість кешу контейнера на весь процес (ConfigCache), тож інший
        // набір розширень у тій самій теці мусить мати свою теку кешу
        $file = $this->extensionsFile();

        return parent::getCacheDir() . '/ext-' . substr(is_file($file) ? (string) md5_file($file) : 'none', 0, 8);
    }
}

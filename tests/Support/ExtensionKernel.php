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
        return parent::getCacheDir() . '/ext-' . substr(md5(self::$root ?? '-'), 0, 8);
    }
}

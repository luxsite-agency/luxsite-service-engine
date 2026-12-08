<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\ServiceSite\SiteTheme;
use PHPUnit\Framework\TestCase;

/**
 * theme.asset('assets/calc.js') — URL файлу з public/ (корінь сайту з паку) з ?v= за вмістом, як theme.url для ключів теми:
 * скрипт окремої сторінки чи стилі кореня паку без ручної версії. Шлях поза public/ чи з «..» — помилка, не читання файлів.
 */
final class SiteThemeAssetTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/theme-asset-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/public/assets', 0o777, true);
        file_put_contents($this->root . '/public/assets/calc.js', 'console.log(1);');
    }

    protected function tearDown(): void
    {
        @unlink($this->root . '/public/assets/calc.js');
        @rmdir($this->root . '/public/assets');
        @rmdir($this->root . '/public');
        @rmdir($this->root);
    }

    public function testVersionedUrlFromFileContent(): void
    {
        $theme = new SiteTheme([], $this->root);
        $v = substr((string) md5_file($this->root . '/public/assets/calc.js'), 0, 8);
        self::assertSame('/assets/calc.js?v=' . $v, $theme->asset('assets/calc.js'));
        self::assertSame('/assets/calc.js?v=' . $v, $theme->asset('/assets/calc.js'));
        self::assertSame('/assets/missing.js', $theme->asset('assets/missing.js'), 'нема файлу — адреса без версії');
    }

    public function testRejectsTraversal(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new SiteTheme([], $this->root))->asset('../config/secrets.yaml');
    }
}

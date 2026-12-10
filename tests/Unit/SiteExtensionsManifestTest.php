<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Extension\SiteExtensions;
use PHPUnit\Framework\TestCase;

/**
 * config/site/extensions.php без ядра: статична перевірка класу бандла для doctor (сервер без vendor) і імена розширень.
 * Рев'ю #112: файл за PSR-4 з тим самим коротким ім'ям, але в іншому просторі імен — бандл не знайдено; ім'я — з літери.
 */
final class SiteExtensionsManifestTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/se-ext-manifest-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/extensions/reports/src', 0777, true);
        mkdir($this->root . '/config/site', 0777, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->root . '/extensions/reports/src/ReportsBundle.php');
        @unlink($this->root . '/config/site/extensions.php');
        foreach (['/extensions/reports/src', '/extensions/reports', '/extensions', '/config/site', '/config', ''] as $dir) {
            @rmdir($this->root . $dir);
        }
    }

    public function testStaticCheckAcceptsBundleInDeclaredNamespace(): void
    {
        $this->bundleFile('Acme\\Reports');
        self::assertTrue($this->report()['loaded']);
    }

    public function testStaticCheckRejectsSameShortNameInOtherNamespace(): void
    {
        $this->bundleFile('Acme\\Other');
        self::assertFalse($this->report()['loaded'], 'коротке ім\'я збігається, простір імен — ні');
    }

    public function testNameMustStartWithLetter(): void
    {
        $this->manifest('9reports');
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('9reports');
        SiteExtensions::load($this->root . '/config/site/extensions.php', $this->root);
    }

    /** @return array{name: string, ref: string, sha: string, bundle: string, loaded: bool} */
    private function report(): array
    {
        $this->manifest('reports');
        $ext = SiteExtensions::load($this->root . '/config/site/extensions.php', $this->root);
        self::assertNotNull($ext);

        return $ext->report(false)[0];
    }

    private function bundleFile(string $namespace): void
    {
        file_put_contents($this->root . '/extensions/reports/src/ReportsBundle.php', "<?php\n\nnamespace {$namespace};\n\nfinal class ReportsBundle\n{\n}\n");
    }

    private function manifest(string $name): void
    {
        file_put_contents($this->root . '/config/site/extensions.php', '<?php return ' . var_export([$name => [
            'bundle' => 'Acme\\Reports\\ReportsBundle', 'path' => 'extensions/reports', 'ref' => 'v1.0.0', 'sha' => str_repeat('a', 40),
            'psr4' => ['Acme\\Reports\\' => ['src/']],
        ]], true) . ';');
    }
}

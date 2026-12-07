<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\SitemapSectionsKernel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** app.sitemap_sections: /sitemap.xml — індекс, /sitemap-<розділ>.xml — сторінки розділу, карта зображень з полів сторінки */
final class SitemapSectionsTest extends HttpKernelTestCase
{
    private string $s;
    private string $host;

    protected static function getKernelClass(): string
    {
        return SitemapSectionsKernel::class;
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->s = bin2hex(random_bytes(4));
        $this->host = "secmap-{$this->s}.example";
        $file = sys_get_temp_dir() . "/secmap-{$this->s}.yaml";
        file_put_contents($file, <<<YAML
            site: {slug: secmap-{$this->s}, name: Map, apex: {$this->host}}
            cities:
              - {slug: main, host: {$this->host}, apex: true, name_nom_uk: Main, name_nom_en: Main}
            pages:
              - {slug: rules, title_en: Rules, updated: 2026-01-05}
              - {slug: AK, parent: rules, title_en: Alaska, updated: 2026-02-07}
              - {slug: secret, parent: rules, title_en: Secret, noindex: true}
              - {slug: under-secret, parent: rules/secret, title_en: Under secret}
              - {slug: unlisted, title_en: Unlisted, in_sitemap: false}
              - {slug: off, title_en: 'Off', active: false}
              - {slug: goods, title_en: Goods, updated: 2026-03-01}
              - {slug: models, parent: goods, title_en: Models, updated: 2026-03-02}
              - {slug: attic, parent: goods, title_en: Attic, template: folder}
              - slug: k-134
                parent: goods/models
                title_en: K-134
                updated: 2026-03-09
                extra: {img: 'https://img.example/a.jpg?w=1&h=2', img_caption: 'K-134 & <co>'}
            YAML);
        $app = new Application(static::$kernel);
        $app->setAutoExit(false);
        $out = new BufferedOutput();
        self::assertSame(0, $app->run(new ArrayInput(['command' => 'app:site:seed', 'file' => $file]), $out), $out->fetch());
        unlink($file);
    }

    protected function tearDown(): void
    {
        $this->db()->executeStatement('DELETE FROM service_site WHERE slug = ?', ["secmap-{$this->s}"]);
        parent::tearDown();
    }

    public function testIndexListsSections(): void
    {
        $xml = $this->xml('/sitemap.xml');
        self::assertSame('sitemapindex', $xml->getName());
        $maps = [];
        foreach ($xml->sitemap as $m) {
            $maps[(string) $m->loc] = (string) $m->lastmod;
        }
        $base = 'https://' . $this->host;
        self::assertSame(["$base/sitemap-knowledge.xml", "$base/sitemap-goods.xml", "$base/sitemap-images.xml"], array_keys($maps));
        self::assertSame('2026-03-09', $maps["$base/sitemap-goods.xml"]);
        self::assertSame('', $maps["$base/sitemap-images.xml"]);
    }

    public function testSectionsSplitPagesWithoutLoss(): void
    {
        self::assertSame(['/', '/rules/', '/rules/AK/'], array_keys($this->urls('/sitemap-knowledge.xml')));
        self::assertSame('2026-02-07', $this->urls('/sitemap-knowledge.xml')['/rules/AK/']);
        self::assertSame(['/goods/' => '2026-03-01', '/goods/models/' => '2026-03-02', '/goods/models/k-134/' => '2026-03-09'], $this->urls('/sitemap-goods.xml'));
    }

    public function testImageMap(): void
    {
        $xml = $this->xml('/sitemap-images.xml');
        self::assertCount(1, $xml->url);
        self::assertSame('https://' . $this->host . '/goods/models/k-134/', (string) $xml->url[0]->loc);
        $image = $xml->url[0]->children('http://www.google.com/schemas/sitemap-image/1.1')->image;
        self::assertSame(['https://img.example/a.jpg?w=1&h=2', 'K-134 & <co>'], [(string) $image->loc, (string) $image->caption]);
    }

    public function testUnknownSectionAndClosedCity(): void
    {
        self::assertSame(404, $this->http('GET', 'https://' . $this->host . '/sitemap-none.xml')->getStatusCode());
        $this->db()->executeStatement('UPDATE service_city SET noindex = 1 WHERE host = ?', [$this->host]);
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        foreach (['/sitemap.xml', '/sitemap-knowledge.xml', '/sitemap-images.xml'] as $path) {
            self::assertSame(404, $this->http('GET', 'https://' . $this->host . $path)->getStatusCode(), $path);
        }
    }

    /** @return array<string, string> шлях → lastmod */
    private function urls(string $path): array
    {
        $out = [];
        foreach ($this->xml($path)->url as $u) {
            $out[(string) parse_url((string) $u->loc, \PHP_URL_PATH)] = (string) $u->lastmod;
        }

        return $out;
    }

    private function xml(string $path): \SimpleXMLElement
    {
        $r = $this->http('GET', 'https://' . $this->host . $path);
        self::assertSame(200, $r->getStatusCode(), $path);
        self::assertSame('application/xml; charset=UTF-8', $r->headers->get('Content-Type'));
        $xml = simplexml_load_string((string) $r->getContent());
        self::assertNotFalse($xml, $path);

        return $xml;
    }

    private function db(): \Doctrine\DBAL\Connection
    {
        return static::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}

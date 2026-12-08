<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServicePage;
use App\Tests\Support\SitemapLocalesKernel;

/**
 * app.sitemap_split_locales: /sitemap.xml — індекс карт /sitemap-<мова>.xml (мови розгортання, в яких є адреси, lastmod — найновіший
 * у мові); у карті мови — лише її адреси, з xhtml:link усіх мов і x-default. Мова поза розгортанням — 404. robots.txt називає всі карти.
 */
final class SitemapLocalesTest extends SeoTestCase
{
    protected static function getKernelClass(): string
    {
        return SitemapLocalesKernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->em()->persist((new ServicePage())->setSite($this->site())->setSlugUk('guide-' . $this->s)->setTitleUk('Гід')->setDescUk('<p>Текст</p>')
            ->setTitleRu('Гид')->setDescRu('<p>Текст</p>')->setTitleEn('Guide')->setDescEn('<p>Text</p>'));
        $this->em()->flush();
    }

    private function get(string $path): array
    {
        $r = $this->http('GET', 'https://' . $this->apex . $path);

        return [$r->getStatusCode(), (string) $r->getContent(), (string) $r->headers->get('Content-Type')];
    }

    public function testIndexAndLocaleSitemaps(): void
    {
        $base = 'https://' . $this->apex;
        [$status, $index, $type] = $this->get('/sitemap.xml');
        self::assertSame(200, $status);
        self::assertStringContainsString('xml', $type);
        self::assertStringContainsString('<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">', $index);
        preg_match_all('~<sitemap><loc>([^<]+)</loc><lastmod>(\d{4}-\d\d-\d\d)</lastmod></sitemap>~', $index, $m);
        self::assertSame([$base . '/sitemap-uk.xml', $base . '/sitemap-ru.xml', $base . '/sitemap-en.xml'], $m[1]);

        [$status, $ru] = $this->get('/sitemap-ru.xml');
        self::assertSame(200, $status);
        self::assertStringContainsString('<loc>' . $base . '/ru/guide-' . $this->s . '/</loc>', $ru);
        self::assertStringNotContainsString('<loc>' . $base . '/guide-' . $this->s . '/</loc>', $ru, 'у карті ru лише ru-адреси');
        self::assertStringNotContainsString('<loc>' . $base . '/en/', $ru);
        foreach (['uk' => '/guide-', 'ru' => '/ru/guide-', 'en' => '/en/guide-', 'x-default' => '/guide-'] as $l => $p) {
            self::assertStringContainsString('<xhtml:link rel="alternate" hreflang="' . $l . '" href="' . $base . $p . $this->s . '/"/>', $ru, $l);
        }
        [$status, $en] = $this->get('/sitemap-en.xml');
        self::assertSame(200, $status);
        self::assertStringContainsString('<loc>' . $base . '/en/guide-' . $this->s . '/</loc>', $en);
        self::assertSame(404, $this->get('/sitemap-de.xml')[0]);

        [, $robots] = $this->get('/robots.txt');
        foreach (['/sitemap.xml', '/sitemap-uk.xml', '/sitemap-ru.xml', '/sitemap-en.xml'] as $p) {
            self::assertStringContainsString('Sitemap: ' . $base . $p . "\n", $robots);
        }
    }
}

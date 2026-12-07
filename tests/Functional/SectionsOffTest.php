<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\SectionsOffKernel;

/**
 * app.fixed_pages.services | districts: індекси розділів вимикаються налаштуванням сайту, як faq чи reviews.
 * false — GET /services/ → 404; адреса — 301 на неї; посилань у меню, на головній, у картах (XML і HTML) нема.
 */
final class SectionsOffTest extends SeoTestCase
{
    protected static function getKernelClass(): string
    {
        return SectionsOffKernel::class;
    }

    public function testBlogAndThanksAre404(): void
    {
        foreach (['/blog/', '/blog/page/2/', '/blog/page/1/', '/blog/anything/', '/thank-you/', '/ru/blog/', '/ru/thank-you/'] as $path) {
            self::assertSame(404, $this->http('GET', 'https://' . $this->apex . $path)->getStatusCode(), $path);
        }
        self::assertStringNotContainsString('/blog/', (string) $this->http('GET', 'https://' . $this->apex . '/sitemap.xml')->getContent());
        self::assertSame([], static::getContainer()->get(\App\ServiceSite\HtmlSitemap::class)->build($this->site(), $this->city($this->apexCityId), 'uk')['posts']);
    }

    /** Файл, якого нема, — одразу 404, а не 301 на «сторінку» зі слешем */
    public function testMissingManifestIs404WithoutSlashRedirect(): void
    {
        foreach (['/site.webmanifest', '/nema.jpg'] as $path) {
            self::assertSame(404, $this->http('GET', 'https://' . $this->apex . $path)->getStatusCode(), $path);
        }
        self::assertSame(301, $this->http('GET', 'https://' . $this->apex . '/contacts')->getStatusCode());
    }

    public function testServicesIndexIs404AndDistrictsRedirectsWithoutLinks(): void
    {
        foreach (['', '/ru'] as $prefix) {
            self::assertSame(404, $this->http('GET', 'https://' . $this->apex . $prefix . '/services/')->getStatusCode());
            $response = $this->http('GET', 'https://' . $this->apex . $prefix . '/districts/');
            self::assertSame(301, $response->getStatusCode());
            self::assertSame($prefix . '/areas/', $response->headers->get('Location'));

            $response = $this->http('GET', 'https://' . $this->apex . $prefix . '/');
            self::assertSame(200, $response->getStatusCode());
            $html = (string) $response->getContent();
            self::assertStringNotContainsString('href="' . $prefix . '/services/"', $html);
            self::assertStringNotContainsString('href="' . $prefix . '/districts/"', $html);
        }
        $xml = (string) $this->http('GET', 'https://' . $this->apex . '/sitemap.xml')->getContent();
        self::assertStringNotContainsString('/services/<', $xml);
        self::assertStringNotContainsString('/districts/<', $xml);

        $map = static::getContainer()->get(\App\ServiceSite\HtmlSitemap::class)->build($this->site(), $this->city($this->apexCityId), 'uk');
        self::assertEmpty(array_intersect(array_column($map['fixed'], 'url'), ['/services/', '/districts/', '/areas/']));
    }
}

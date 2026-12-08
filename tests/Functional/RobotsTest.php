<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceCity;

/** robots.txt рушія без змін (шаблон services/robots.txt.twig віддає ті самі байти); місто під noindex — Disallow: / */
final class RobotsTest extends SeoTestCase
{
    public function testDefaultRobotsUnchanged(): void
    {
        $r = $this->http('GET', 'https://' . $this->apex . '/robots.txt');
        self::assertSame(200, $r->getStatusCode());
        self::assertSame('text/plain; charset=UTF-8', $r->headers->get('Content-Type'));
        self::assertSame("User-agent: *\nAllow: /\nDisallow: /lead\nDisallow: /application/\nDisallow: /thank-you/\nDisallow: /ru/thank-you/\n"
            . "Disallow: /connect/\nDisallow: /login\n\nSitemap: https://" . $this->apex . "/sitemap.xml\n", (string) $r->getContent());
    }

    public function testLocaleSitemapsOffByDefault(): void
    {
        self::assertSame(404, $this->http('GET', 'https://' . $this->apex . '/sitemap-ru.xml')->getStatusCode());
        self::assertStringContainsString('<urlset', (string) $this->http('GET', 'https://' . $this->apex . '/sitemap.xml')->getContent());
    }

    public function testNoindexCityDisallowsAll(): void
    {
        $this->em()->find(ServiceCity::class, $this->apexCityId)->setNoindex(true);
        $this->em()->flush();
        self::assertSame("User-agent: *\nDisallow: /\n", (string) $this->http('GET', 'https://' . $this->apex . '/robots.txt')->getContent());
    }
}

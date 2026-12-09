<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceCity;
use App\Tests\Support\RobotsTemplateKernel;

/**
 * Пак задає свій robots.txt шаблоном (перенесений сайт: правила для ботів 1:1), адреси карт — змінна sitemaps.
 * Місто під noindex усе одно отримує Disallow: / — шаблон паку цю гілку не перекриває.
 */
final class RobotsTemplateTest extends SeoTestCase
{
    protected static function getKernelClass(): string
    {
        return RobotsTemplateKernel::class;
    }

    public function testPackTemplateAndNoindexStillWins(): void
    {
        $body = (string) $this->http('GET', 'https://' . $this->apex . '/robots.txt')->getContent();
        self::assertStringContainsString("# pack robots\nUser-agent: GPTBot\nDisallow: /\n", $body);
        self::assertStringContainsString('Sitemap: https://' . $this->apex . "/sitemap.xml\n", $body);
        $this->em()->find(ServiceCity::class, $this->apexCityId)->setNoindex(true);
        $this->em()->flush();
        self::assertSame("User-agent: *\nDisallow: /\n", (string) $this->http('GET', 'https://' . $this->apex . '/robots.txt')->getContent());
    }
}

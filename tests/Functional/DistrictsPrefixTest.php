<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceDistrict;
use App\Tests\Support\DistrictsPrefixKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\KernelInterface;

final class DistrictsPrefixTest extends SeoTestCase
{
    /** @var list<string> */
    private static array $locales = [];

    protected static function createKernel(array $options = []): KernelInterface
    {
        return new DistrictsPrefixKernel(['app.locales' => self::$locales]);
    }

    protected function setUp(): void
    {
        self::$locales = $this->dataName() === 'en' ? ['en'] : ['uk', 'ru'];
        parent::setUp();
        $this->site()->setLocales(self::$locales);
        $this->city($this->apexCityId)->setNameNomEn('Melbourne');
        $this->em()->find(ServiceDistrict::class, $this->districtId)
            ->setSlugUk('centre')->setSlugRu('centr')->setSlugEn('central')
            ->setNameRu('Центр')->setNameEn('Central')->setIsPrimary(true);
        $this->em()->flush();
        $this->em()->clear();
    }

    public static function deployments(): iterable
    {
        yield 'uk-ru' => ['centre', 'Райони обслуговування', [
            '/uk/districts/centre/' => '/service-areas/centre/',
            '/ru/districts/' => '/ru/service-areas/',
            '/ru/districts/centr/' => '/ru/service-areas/centr/',
        ]];
        yield 'en' => ['central', 'Service areas', [
            '/en/districts/central/' => '/service-areas/central/',
        ]];
    }

    #[DataProvider('deployments')]
    public function testDistrictPagesUseConfiguredPrefix(string $slug, string $heading, array $localizedRedirects): void
    {
        $base = 'https://' . $this->apex;
        $index = $this->http('GET', $base . '/service-areas/');
        self::assertSame(200, $index->getStatusCode());
        self::assertMatchesRegularExpression('~<h1[^>]*>\s*' . preg_quote($heading, '~') . '(?:\s|<)~', (string) $index->getContent());
        self::assertStringContainsString('href="/service-areas/' . $slug . '/"', (string) $index->getContent());

        $show = $this->http('GET', $base . '/service-areas/' . $slug . '/');
        self::assertSame(200, $show->getStatusCode());
        self::assertStringContainsString('<link rel="canonical" href="' . $base . '/service-areas/' . $slug . '/">', (string) $show->getContent());

        foreach ($localizedRedirects + [
            '/districts/' => '/service-areas/',
            '/districts/' . $slug => '/service-areas/' . $slug . '/',
            '/districts/' . $slug . '/' => '/service-areas/' . $slug . '/',
            '/districts/' . $slug . '/?Itemid=1&utm_source=test' => '/service-areas/' . $slug . '/?utm_source=test',
        ] as $old => $new) {
            $redirect = $this->http('GET', $base . $old);
            self::assertSame(301, $redirect->getStatusCode(), $old);
            self::assertSame($base . $new, $redirect->headers->get('Location'));
        }

        $crossCity = $this->http('GET', 'https://' . $this->branch . '/service-areas/' . $slug . '/');
        self::assertSame(301, $crossCity->getStatusCode());
        self::assertSame($base . '/service-areas/' . $slug . '/', $crossCity->headers->get('Location'));

        $sitemap = $this->http('GET', $base . '/sitemap.xml');
        self::assertSame(200, $sitemap->getStatusCode());
        self::assertStringContainsString('<loc>' . $base . '/service-areas/</loc>', (string) $sitemap->getContent());
        self::assertStringContainsString('<loc>' . $base . '/service-areas/' . $slug . '/</loc>', (string) $sitemap->getContent());
        self::assertStringNotContainsString('/districts/', (string) $sitemap->getContent());
    }
}

<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Repository\ServiceCityRepository;
use App\Repository\ServiceItemRepository;
use App\ServiceSite\CatalogUrls;
use App\ServiceSite\FixedPages;
use App\ServiceSite\LegacyUrls;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class DistrictsPrefixUrlsTest extends TestCase
{
    public function testDefaultQueryPatternFollowsDistrictsPrefix(): void
    {
        self::assertSame('#^/(ru/)?(services|districts|blog)(/|$)#', LegacyUrls::ENGINE_STRIP_QUERY_PATHS);
        self::assertSame(LegacyUrls::ENGINE_STRIP_QUERY_PATHS, $this->legacy(new CatalogUrls())->defaultStripQueryPaths());

        $legacy = $this->legacy(new CatalogUrls('flat', 'blog', districtsPrefix: 'service-areas'));
        self::assertSame('#^/(ru/)?(services|service-areas|blog)(/|$)#', $legacy->defaultStripQueryPaths());
        $engine = $this->legacy(new CatalogUrls(districtsPrefix: 'service-areas'), [
            'strip_query_paths' => LegacyUrls::ENGINE_STRIP_QUERY_PATHS,
        ]);
        foreach ([$legacy, $engine] as $urls) {
            self::assertSame('https://example.test/service-areas/', $urls->cleanQueryTarget(
                Request::create('https://example.test/service-areas/?Itemid=1'),
            ));
            self::assertNull($urls->cleanQueryTarget(Request::create('https://example.test/districts/?Itemid=1')));
        }
    }

    public function testRootAndSlugCatalogReserveBothDistrictsPrefixes(): void
    {
        foreach (['root', 'slug'] as $scheme) {
            $catalog = new CatalogUrls($scheme, districtsPrefix: 'service-areas');
            self::assertTrue($catalog->isReservedCategorySlug('service-areas'));
            self::assertTrue($catalog->isReservedCategorySlug('districts'));
        }
    }

    public function testDistrictRedirectComposesWithConfiguredLocaleRedirect(): void
    {
        $legacy = $this->legacy(new CatalogUrls('root', 'blog', districtsPrefix: 'service-areas'), [
            'prefix_redirects' => ['/uk/' => '/'],
        ]);
        $request = Request::create('https://example.test/uk/districts/centre');

        self::assertSame('https://example.test/service-areas/centre/', $legacy->legacyTarget($request, $request->getPathInfo()));
        self::assertNull($legacy->legacyTarget($request, '/districts/centre/extra/'));
        self::assertNull($this->legacy(new CatalogUrls())->legacyTarget($request, '/districts/centre/'));
    }

    public function testOffSectionUsesConfiguredIndex(): void
    {
        $pages = ['districts' => false];
        self::assertTrue(FixedPages::isOffSection('/ru/service-areas/', $pages, 'service-areas'));
        self::assertFalse(FixedPages::isOffSection('/districts/', $pages, 'service-areas'));
    }

    private function legacy(CatalogUrls $catalog, array $clean = []): LegacyUrls
    {
        return new LegacyUrls(
            $this->createStub(ServiceItemRepository::class),
            $this->createStub(ServiceCityRepository::class),
            $catalog,
            $this->createStub(UrlGeneratorInterface::class),
            cleanUrls: $clean,
        );
    }
}

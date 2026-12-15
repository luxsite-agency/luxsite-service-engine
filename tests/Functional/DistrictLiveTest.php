<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceDistrict;
use App\Entity\ServicePage;
use App\ServiceSite\HtmlSitemap;
use App\ServiceSite\RelationManager;
use App\Tests\Support\DistrictLiveKernel;

final class DistrictLiveTest extends SeoTestCase
{
    protected static function getKernelClass(): string
    {
        return DistrictLiveKernel::class;
    }

    protected function setUp(): void
    {
        DistrictLiveKernel::$districtLive = match ($this->name()) {
            'testDisabled' => null,
            'testWithoutRedirect' => ['relation' => 'district_cases', 'min' => 1, 'redirect' => null],
            'testMinimumTwo' => ['relation' => 'district_cases', 'min' => 2, 'redirect' => '/projects/'],
            'testDirectRelation' => ['relation' => 'district_items', 'min' => 1, 'redirect' => '/projects/'],
            default => ['relation' => 'district_cases', 'min' => 1, 'redirect' => '/projects/'],
        };
        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->db()->executeStatement("DELETE FROM service_relation WHERE from_type = 'page' AND from_id IN (SELECT id FROM service_page WHERE site_id = ?)", [$this->siteId]);
        $this->db()->executeStatement("DELETE FROM service_relation WHERE from_type = 'district' AND from_id = ?", [$this->districtId]);
        parent::tearDown();
    }

    public function testDisabled(): void
    {
        self::assertSame(200, $this->http('GET', $this->url())->getStatusCode());
        self::assertStringContainsString($this->url(), (string) $this->http('GET', 'https://' . $this->apex . '/sitemap.xml')->getContent());
    }

    public function testMinimumOneAndActiveCaseChanges(): void
    {
        $response = $this->http('GET', $this->url());
        self::assertSame(301, $response->getStatusCode());
        self::assertSame('/projects/', $response->headers->get('Location'));
        self::assertSame('/ru/projects/', $this->http('GET', $this->url('ru'))->headers->get('Location'));

        $this->district()->setNameEn('District');
        $caseId = $this->addCase('first')->getId();
        $live = $this->http('GET', $this->url());
        self::assertSame(200, $live->getStatusCode());
        // en is translated but not live yet: no hreflang / switcher link to a 301
        self::assertStringNotContainsString('hreflang="en"', (string) $live->getContent());
        self::assertSame('/en/projects/', $this->http('GET', $this->url('en'))->headers->get('Location'));
        $xml = (string) $this->http('GET', 'https://' . $this->apex . '/sitemap.xml')->getContent();
        self::assertStringNotContainsString($this->url('en'), $xml);

        $this->db()->update('service_page', ['title_en' => 'Case'], ['id' => $caseId]);
        self::assertSame(200, $this->http('GET', $this->url('en'))->getStatusCode());
        self::assertStringContainsString('hreflang="en"', (string) $this->http('GET', $this->url())->getContent());

        $this->db()->update('service_page', ['active' => 0], ['id' => $caseId]);
        self::assertSame(301, $this->http('GET', $this->url())->getStatusCode());
    }

    public function testMinimumTwo(): void
    {
        $this->addCase('first');
        self::assertSame(301, $this->http('GET', $this->url())->getStatusCode());
        $this->addCase('second');
        self::assertSame(200, $this->http('GET', $this->url())->getStatusCode());
    }

    public function testWithoutRedirect(): void
    {
        self::assertSame(404, $this->http('GET', $this->url())->getStatusCode());
    }

    public function testDirectRelation(): void
    {
        self::assertSame(301, $this->http('GET', $this->url())->getStatusCode());
        static::getContainer()->get(RelationManager::class)->set($this->district(), 'district_items', [$this->itemId]);
        self::assertSame(200, $this->http('GET', $this->url())->getStatusCode());
    }

    public function testListsAndSitemap(): void
    {
        $city = $this->city($this->apexCityId);
        // сусіди виводяться в тексті району, тож район з описом
        $this->district()->setGroupUk('Test group')->setIsPrimary(true)->setDescUk('<p>District text.</p>');
        $live = (new ServiceDistrict())->setCity($city)->setSlugUk('live')->setNameUk('Live neighbour')->setGroupUk('Test group')->setActive(true);
        $dark = (new ServiceDistrict())->setCity($city)->setSlugUk('dark')->setNameUk('Unpublished neighbour')->setGroupUk('Test group')->setActive(true);
        $this->em()->persist($live);
        $this->em()->persist($dark);
        $this->em()->flush();
        $this->addCase('first', [$this->districtId, $live->getId()]);

        $base = 'https://' . $this->apex;
        $index = (string) $this->http('GET', $base . '/districts/')->getContent();
        self::assertStringContainsString('href="/districts/live/"', $index);
        self::assertStringContainsString('Unpublished neighbour', $index);
        self::assertStringContainsString('Працюємо тут, сторінку ще не опубліковано', $index);
        self::assertStringNotContainsString('href="/districts/dark/"', $index);

        $xml = (string) $this->http('GET', $base . '/sitemap.xml')->getContent();
        self::assertStringContainsString($base . '/districts/live/', $xml);
        self::assertStringNotContainsString($base . '/districts/dark/', $xml);
        $map = static::getContainer()->get(HtmlSitemap::class)->build($this->site(), $this->city($this->apexCityId), 'uk');
        $sections = array_column($map['fixed'], null, 'url');
        $districtUrls = array_column($sections['/districts/']['children'], 'url');
        self::assertContains('/districts/live/', $districtUrls);
        self::assertNotContains('/districts/dark/', $districtUrls);

        $page = (string) $this->http('GET', $this->url())->getContent();
        self::assertStringContainsString('href="/districts/live/"', $page);
        self::assertStringNotContainsString('Unpublished neighbour', $page);
    }

    private function district(): ServiceDistrict
    {
        $district = $this->em()->find(ServiceDistrict::class, $this->districtId);
        self::assertNotNull($district);

        return $district;
    }

    private function addCase(string $slug, ?array $districtIds = null): ServicePage
    {
        $case = (new ServicePage())->setSite($this->site())->setSlugUk($slug)->setTitleUk('Case')->setActive(true);
        $this->em()->persist($case);
        $this->em()->flush();
        static::getContainer()->get(RelationManager::class)->set($case, 'case_districts', $districtIds ?? [$this->districtId]);

        return $case;
    }

    private function url(string $locale = 'uk'): string
    {
        return 'https://' . $this->apex . ($locale === 'uk' ? '' : '/' . $locale) . '/districts/district-' . $this->s . '/';
    }
}

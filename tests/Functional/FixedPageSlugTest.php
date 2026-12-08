<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServicePage;
use App\ServiceSite\RootSlugs;
use App\Tests\Support\FixedPageSlugKernel;

/**
 * Перенесений сайт, де /faq/ і /about/ — звичайні сторінки: app.fixed_pages.<ключ>: false звільняє адресу фіксованого
 * розділу для сторінки app.pages (маршрут розділу не збігається, адмінка й seed не вважають слаг зайнятим).
 * Увімкнений розділ (reviews: true) адресу тримає, як і раніше.
 */
final class FixedPageSlugTest extends SeoTestCase
{
    protected static function getKernelClass(): string
    {
        return FixedPageSlugKernel::class;
    }

    private function page(string $slug, string $title): ServicePage
    {
        $page = (new ServicePage())->setSite($this->site())->setSlugUk($slug)->setTitleUk($title)->setDescUk('<p>' . $title . ' — текст</p>')
            ->setTitleRu($title . ' ru')->setDescRu('<p>' . $title . ' ru — текст</p>');
        $this->em()->persist($page);
        $this->em()->flush();

        return $page;
    }

    public function testDisabledFixedPageAddressServesThePage(): void
    {
        $this->page('faq', 'Питання юриста');
        $this->page('about', 'Про проєкт');
        foreach (['/faq/' => 'Питання юриста — текст', '/ru/faq/' => 'Питання юриста ru — текст', '/about/' => 'Про проєкт — текст', '/ru/about/' => 'Про проєкт ru — текст'] as $path => $text) {
            $r = $this->http('GET', 'https://' . $this->apex . $path);
            self::assertSame(200, $r->getStatusCode(), $path);
            self::assertStringContainsString($text, (string) $r->getContent(), $path);
        }
        $xml = (string) $this->http('GET', 'https://' . $this->apex . '/sitemap.xml')->getContent();
        foreach (['/faq/', '/about/', '/ru/faq/'] as $path) {
            self::assertSame(1, substr_count($xml, '<loc>https://' . $this->apex . $path . '</loc>'), $path . ': у карті один раз — як сторінка, не як розділ');
        }
    }

    public function testWithoutPageDisabledAddressIs404(): void
    {
        self::assertSame(404, $this->http('GET', 'https://' . $this->apex . '/faq/')->getStatusCode());
        self::assertSame(404, $this->http('GET', 'https://' . $this->apex . '/about/')->getStatusCode());
    }

    public function testSlugOfDisabledSectionIsFreeEnabledIsTaken(): void
    {
        $slugs = static::getContainer()->get(RootSlugs::class);
        $free = (new ServicePage())->setSite($this->site())->setSlugUk('faq')->setTitleUk('FAQ');
        self::assertSame([], $slugs->conflictsFor($free, 'uk'));
        $about = (new ServicePage())->setSite($this->site())->setSlugUk('about')->setTitleUk('About');
        self::assertSame([], $slugs->conflictsFor($about, 'uk'));
        $taken = (new ServicePage())->setSite($this->site())->setSlugUk('reviews')->setTitleUk('Reviews');
        self::assertNotSame([], $slugs->conflictsFor($taken, 'uk'), 'увімкнений розділ адресу тримає');
    }
}

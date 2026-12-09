<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceCategory;
use App\Entity\ServiceItem;
use App\ServiceSite\CatalogUrls;
use App\Tests\Support\RootCatalogKernel;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Дочірня послуга (ServiceItem.parent, 09.12.2026): її адреса наслідує шлях батьківської —
 * /<категорія>/<батьківська>/<дочірня>/ (схема root). Дія → результат:
 *  - відкрити адресу через батьківську → 200, canonical на себе, у крихтах батьківська;
 *  - відкрити стару коротку адресу /<категорія>/<дочірня>/ або адресу під чужою батьківською → 301 на справжню;
 *  - сторінка категорії не показує дочірніх, сторінка батьківської показує;
 *  - sitemap віддає дочірню лише за довгою адресою;
 *  - зміна slug батьківської → авто-301 і для дочірньої;
 *  - батьківською не може бути сама послуга, дочірня чи послуга іншої категорії.
 */
final class ItemParentTest extends SeoTestCase
{
    private int $childId;
    private string $cat;
    private string $parent;
    private string $child;

    protected static function getKernelClass(): string
    {
        return RootCatalogKernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->cat = 'cat-' . $this->s;
        $this->parent = 'item-' . $this->s;
        $this->child = 'child-' . $this->s;
        $em = $this->em();
        $parent = $em->find(ServiceItem::class, $this->itemId);
        $child = (new ServiceItem())->setSite($this->site())->setCategory($parent->getCategory())->setSlugUk($this->child)
            ->setTitleUk('Дочірня послуга')->setTitleRu('Дочерняя услуга')->setActive(true)->setParent($parent);
        $em->persist($child);
        $em->flush();
        $this->childId = (int) $child->getId();
        $em->clear();
    }

    private function get(string $path): \Symfony\Component\HttpFoundation\Response
    {
        return $this->http('GET', 'https://' . $this->apex . $path);
    }

    public function testChildLivesUnderParentPath(): void
    {
        $path = "/{$this->cat}/{$this->parent}/{$this->child}/";
        $r = $this->get($path);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getContent());
        $html = (string) $r->getContent();
        self::assertStringContainsString('<link rel="canonical" href="https://' . $this->apex . $path . '"', $html);
        self::assertStringContainsString('Дочірня послуга', $html);
        self::assertStringContainsString('href="/' . $this->cat . '/' . $this->parent . '/"', $html, 'у крихтах — батьківська');

        $ru = $this->get('/ru' . $path);
        self::assertSame(200, $ru->getStatusCode());
        self::assertStringContainsString('<link rel="canonical" href="https://' . $this->apex . '/ru' . $path . '"', (string) $ru->getContent());
    }

    public function testShortAndForeignParentAddressesRedirect(): void
    {
        $canonical = "/{$this->cat}/{$this->parent}/{$this->child}/";
        $short = $this->get("/{$this->cat}/{$this->child}/?utm_source=x");
        self::assertSame(301, $short->getStatusCode());
        self::assertSame($canonical . '?utm_source=x', $short->headers->get('Location'));

        $foreign = $this->get("/{$this->cat}/hidden-{$this->s}/{$this->child}/");
        self::assertSame(301, $foreign->getStatusCode());
        self::assertSame($canonical, $foreign->headers->get('Location'));

        $nested = $this->get("/{$this->cat}/{$this->child}/{$this->parent}/");
        self::assertSame(301, $nested->getStatusCode(), 'звичайна послуга під «батьківською» → її справжня адреса');
        self::assertSame("/{$this->cat}/{$this->parent}/", $nested->headers->get('Location'));

        self::assertSame(404, $this->get("/{$this->cat}/{$this->parent}/nope-{$this->s}/")->getStatusCode());
    }

    public function testListingsAndSitemap(): void
    {
        $childHref = 'href="/' . $this->cat . '/' . $this->parent . '/' . $this->child . '/"';
        $category = (string) $this->get("/{$this->cat}/")->getContent();
        self::assertStringNotContainsString($childHref, $category, 'категорія показує лише послуги верхнього рівня');
        self::assertStringContainsString('href="/' . $this->cat . '/' . $this->parent . '/"', $category);

        $parentPage = (string) $this->get("/{$this->cat}/{$this->parent}/")->getContent();
        self::assertStringContainsString($childHref, $parentPage, 'батьківська сторінка посилається на дочірні');

        $sitemap = (string) $this->get('/sitemap.xml')->getContent();
        self::assertStringContainsString("/{$this->cat}/{$this->parent}/{$this->child}/</loc>", $sitemap);
        self::assertStringNotContainsString("/{$this->cat}/{$this->child}/</loc>", $sitemap);

        $urls = static::getContainer()->get(CatalogUrls::class);
        self::assertSame($this->child, $urls->itemSlugFromPath("/{$this->cat}/{$this->parent}/{$this->child}/"), 'заявка з дочірньої сторінки знає послугу');
    }

    public function testParentSlugChangeMovesChild(): void
    {
        $em = $this->em();
        $parent = $em->find(ServiceItem::class, $this->itemId);
        $parent->setSlugUk('moved-' . $this->s);
        $em->flush();
        $em->clear();

        self::assertSame("/{$this->cat}/moved-{$this->s}/", $this->target("/{$this->cat}/{$this->parent}/"));
        self::assertSame("/{$this->cat}/moved-{$this->s}/{$this->child}/", $this->target("/{$this->cat}/{$this->parent}/{$this->child}/"));
        self::assertSame(200, $this->get("/{$this->cat}/moved-{$this->s}/{$this->child}/")->getStatusCode());
    }

    public function testParentValidation(): void
    {
        $em = $this->em();
        $validator = static::getContainer()->get(ValidatorInterface::class);
        $parent = $em->find(ServiceItem::class, $this->itemId);
        $child = $em->find(ServiceItem::class, $this->childId);
        $other = $em->find(ServiceItem::class, $this->hiddenItemId);
        self::assertCount(0, $validator->validate($child));

        $parent->setParent($parent);
        self::assertGreaterThan(0, \count($validator->validate($parent)), 'сама собі батьківська');
        $parent->setParent($other);
        self::assertGreaterThan(0, \count($validator->validate($parent)), 'послуга з дочірніми не може стати дочірньою');
        $parent->setParent(null);
        $other->setParent($child);
        self::assertGreaterThan(0, \count($validator->validate($other)), 'батьківська не може бути дочірньою: один рівень');
        $other->setParent(null);

        $category2 = (new ServiceCategory())->setSite($this->site())->setSlugUk('cat2-' . $this->s)->setTitleUk('Друга категорія')->setActive(true);
        $em->persist($category2);
        $parent->setCategory($category2);
        self::assertGreaterThan(0, \count($validator->validate($parent)), 'батьківську не можна перенести в іншу категорію без дочірніх');
    }

    public function testParentHiddenInCity(): void
    {
        // батьківська не надається у філії: дочірня там жива, але без посилання на батьківську; категорії без послуг верхнього рівня в sitemap нема
        $em = $this->em();
        $parent = $em->find(ServiceItem::class, $this->itemId);
        $parent->addHiddenCity($this->city($this->branchCityId));
        $em->flush();
        $em->clear();

        $r = $this->http('GET', 'https://' . $this->branch . "/{$this->cat}/{$this->parent}/{$this->child}/");
        self::assertSame(200, $r->getStatusCode());
        self::assertStringNotContainsString('href="/' . $this->cat . '/' . $this->parent . '/"', (string) $r->getContent(), 'мертвої батьківської в крихтах нема');

        $sitemap = (string) $this->http('GET', 'https://' . $this->branch . '/sitemap.xml')->getContent();
        self::assertStringContainsString("/{$this->cat}/{$this->parent}/{$this->child}/</loc>", $sitemap, 'дочірня в карті є');
        self::assertStringNotContainsString("/{$this->cat}/</loc>", $sitemap, 'категорія без послуг верхнього рівня — поза картою (її сторінка 404)');
        self::assertSame(404, $this->http('GET', 'https://' . $this->branch . "/{$this->cat}/")->getStatusCode());
    }
}

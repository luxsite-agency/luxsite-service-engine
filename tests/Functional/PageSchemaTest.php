<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceCity;
use App\Entity\ServicePage;
use App\Tests\Support\PageSchemaKernel;

/**
 * Граф JSON-LD сторінки з паку (app.page_schema, 02.12.2026): на сторінках app.pages і головній — BreadcrumbList (з логічним
 * батьком без зміни адреси), WebSite (лише головна), вузли бренду з паку однаково на всіх сторінках, WebPage з датами з extra
 * сторінки й полями з паку, додаткові вузли окремих сторінок, FAQPage з <details><summary> тексту в тому ж порядку.
 * Мова поза app.page_schema.locales — без графа (як на сайті, що переїжджає).
 */
final class PageSchemaTest extends SeoTestCase
{
    protected static function getKernelClass(): string
    {
        return PageSchemaKernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $em = $this->em();
        $em->find(ServiceCity::class, $this->apexCityId)->setMetaTitleEn('NY Guide: The Complete Guide | Guide Org')->setMetaDescEn('Home description');
        $em->persist((new ServicePage())->setSite($this->site())->setSlugUk('injured-workers')
            ->setTitleEn('For injured workers')->setDescEn('<p>Hub.</p>')->setTitleRu('Работникам'));
        $em->persist((new ServicePage())->setSite($this->site())->setSlugUk('payment-schedule')
            ->setTitleEn('When you get paid')->setMetaTitleEn('When Does Comp Start Paying? | Guide Org')
            ->setMetaDescEn('Paid after a 7-day waiting period.')->setH1En('When do payments start?')
            ->setDescEn('<p class="lede">Intro.</p><div class="faq"><details><summary>When does it start?</summary><p>On the <b>14th</b> day &amp; later.</p></details>'
                . "\n<details open><summary>Weekly or biweekly?</summary>\n  <p>Biweekly.</p>\n  <p>Two weeks at a time.</p></details></div>")
            ->setTitleRu('Когда платят')->setDescRu('<details><summary>Вопрос?</summary><p>Ответ.</p></details>')
            ->setExtra(['published' => ['en' => '2026-07-31'], 'modified' => ['en' => '2026-12-02'], 'reviewed' => ['en' => '2026-10-07'], 'crumb_parent' => ['en' => 'injured-workers'],
                'ld_name' => ['en' => 'When Does Comp Start Paying? | Guide Org | Brand'], 'ld_description' => ['en' => 'Older WebPage description.']]));
        $em->persist((new ServicePage())->setSite($this->site())->setSlugUk('benefit-calculator')
            ->setTitleEn('Benefit calculator')->setDescEn('<p>Calc.</p>'));
        $em->flush();
        $em->clear();
    }

    /** @return list<array<string, mixed>> */
    private function ld(string $path, ?int &$status = null): array
    {
        $r = $this->http('GET', 'https://' . $this->apex . $path);
        $status = $r->getStatusCode();
        preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', (string) $r->getContent(), $m);

        return array_map(static fn (string $j): array => json_decode($j, true, 512, \JSON_THROW_ON_ERROR), $m[1]);
    }

    /** @param list<array<string, mixed>> $nodes */
    private function types(array $nodes): array
    {
        return array_map(static fn (array $n): string => implode('+', (array) $n['@type']), $nodes);
    }

    /** @param list<array<string, mixed>> $nodes */
    private function node(array $nodes, string $type): array
    {
        foreach ($nodes as $n) {
            if (implode('+', (array) $n['@type']) === $type) {
                return $n;
            }
        }
        self::fail("нема вузла $type");
    }

    public function testPageGraph(): void
    {
        $base = 'https://' . $this->apex;
        $ld = $this->ld('/payment-schedule/', $status);
        self::assertSame(200, $status);
        self::assertSame(['BreadcrumbList', 'Organization', 'Attorney+LegalService', 'WebPage', 'FAQPage'], $this->types($ld));

        self::assertSame([
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => $base . '/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'New York Guide', 'item' => $base . '/'],
            ['@type' => 'ListItem', 'position' => 3, 'name' => 'For injured workers', 'item' => $base . '/injured-workers/'],
            ['@type' => 'ListItem', 'position' => 4, 'name' => 'When you get paid', 'item' => $base . '/payment-schedule/'],
        ], $this->node($ld, 'BreadcrumbList')['itemListElement'], 'логічний батько з extra — у крихтах, адреса сторінки та сама');

        self::assertSame(['@context' => 'https://schema.org', '@type' => 'Organization', '@id' => $base . '/#org', 'name' => 'Guide Org', 'url' => $base . '/'], $this->node($ld, 'Organization'));
        self::assertSame('+15550000000', $this->node($ld, 'Attorney+LegalService')['telephone']);

        $wp = $this->node($ld, 'WebPage');
        self::assertSame('When Does Comp Start Paying? | Guide Org | Brand', $wp['name'], 'поле з extra (fields.name) перекриває <title>');
        self::assertSame('Older WebPage description.', $wp['description'], 'і description — з extra');
        self::assertSame($base . '/payment-schedule/', $wp['url']);
        self::assertSame('2026-07-31', $wp['datePublished']);
        self::assertSame('2026-12-02', $wp['dateModified']);
        self::assertSame('2026-10-07', $wp['lastReviewed']);
        self::assertSame(['@id' => $base . '/#website'], $wp['isPartOf']);
        self::assertSame(['@type' => 'Person', 'name' => 'Jane Lawyer', 'url' => $base . '/attorney/'], $wp['author']);
        self::assertSame(['.lede', '.keyfacts'], $wp['speakable']['cssSelector']);

        self::assertSame([
            ['@type' => 'Question', 'name' => 'When does it start?', 'acceptedAnswer' => ['@type' => 'Answer', 'text' => 'On the 14th day & later.']],
            ['@type' => 'Question', 'name' => 'Weekly or biweekly?', 'acceptedAnswer' => ['@type' => 'Answer', 'text' => 'Biweekly. Two weeks at a time.']],
        ], $this->node($ld, 'FAQPage')['mainEntity'], 'питання з <summary> у порядку сторінки, відповідь — текст без тегів');
    }

    public function testBrandNodesSameOnEveryPageAndPageNodesOnlyWhereConfigured(): void
    {
        $a = $this->ld('/payment-schedule/');
        $b = $this->ld('/benefit-calculator/');
        self::assertSame(['BreadcrumbList', 'Organization', 'Attorney+LegalService', 'WebPage', 'WebApplication'], $this->types($b), 'без FAQ у тексті — без FAQPage');
        self::assertSame($this->node($a, 'Attorney+LegalService'), $this->node($b, 'Attorney+LegalService'));
        self::assertSame('https://' . $this->apex . '/benefit-calculator/', $this->node($b, 'WebApplication')['url']);
        self::assertArrayNotHasKey('datePublished', $this->node($b, 'WebPage'), 'нема дати в extra — нема й поля');
        self::assertSame('Benefit calculator - CI SEO Site', $this->node($b, 'WebPage')['name'], 'без extra — name = <title> сторінки');
        self::assertCount(3, $this->node($b, 'BreadcrumbList')['itemListElement']);
    }

    /** Р87-1: екранована розмітка у відповіді FAQ лишається текстом JSON-LD, а не закриває <script> */
    public function testEscapedMarkupInFaqDoesNotCloseScript(): void
    {
        $this->em()->persist((new ServicePage())->setSite($this->site())->setSlugUk('faq-markup')->setTitleEn('FAQ')
            ->setDescEn('<details><summary>Q &lt;!-- ?</summary><p>Use &lt;/script&gt;&lt;img src=x onerror=alert(1)&gt; &amp; go</p></details>'));
        $this->em()->flush();

        $html = (string) $this->http('GET', 'https://' . $this->apex . '/faq-markup/')->getContent();
        self::assertStringNotContainsString('</script><img', $html);
        $faq = $this->node($this->ld('/faq-markup/'), 'FAQPage');
        self::assertSame('Q <!-- ?', $faq['mainEntity'][0]['name']);
        self::assertSame('Use </script><img src=x onerror=alert(1)> & go', $faq['mainEntity'][0]['acceptedAnswer']['text'], 'для пошуковика текст той самий');
    }

    public function testHomeGraph(): void
    {
        $base = 'https://' . $this->apex;
        $ld = $this->ld('/', $status);
        self::assertSame(200, $status);
        self::assertSame(['BreadcrumbList', 'WebSite', 'Organization', 'Attorney+LegalService', 'WebPage'], $this->types($ld));
        self::assertSame([
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => $base . '/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'New York Guide', 'item' => $base . '/'],
        ], $this->node($ld, 'BreadcrumbList')['itemListElement']);
        $wp = $this->node($ld, 'WebPage');
        self::assertSame('NY Guide: The Complete Guide | Guide Org | Brand', $wp['name'], 'home.name перекриває <title> головної, як fields на сторінках');
        self::assertSame('Home description', $wp['description']);
        self::assertSame($base . '/', $wp['url']);
        self::assertSame('2026-10-31', $wp['dateModified']);
        self::assertSame('Guide Org', $this->node($ld, 'WebSite')['name']);
    }

    public function testLocaleOutsideGraphHasNoJsonLd(): void
    {
        self::assertSame([], $this->ld('/ru/payment-schedule/', $status), 'ru не в locales і не в faq_locales — без розмітки');
        self::assertSame(200, $status);
        self::assertSame([], $this->ld('/ru/'));
    }
}

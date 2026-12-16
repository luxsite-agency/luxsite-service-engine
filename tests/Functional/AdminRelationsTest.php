<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\RelationsKernel;

/** Вкладка «Зв'язки» в адмінці (app.relations): є лише там, де для типу запису є зв'язок; форма пише їх при збереженні запису. */
final class AdminRelationsTest extends SeoTestCase
{
    protected static function getKernelClass(): string
    {
        return RelationsKernel::class;
    }

    protected function tearDown(): void
    {
        $this->db()->executeStatement("DELETE FROM service_relation WHERE from_type = 'post' AND from_id = ?", [$this->postId]);
        parent::tearDown();
    }

    public function testTabIsShownOnlyForTypesWithRelations(): void
    {
        $this->login($this->adminHost, $this->adminEmail, $this->password);

        $post = (string) $this->http('GET', $this->url('service-post/' . $this->postId . '/edit'))->getContent();
        self::assertStringContainsString('Зв\'язки', $post, 'у статті є прямі зв\'язки');
        self::assertStringContainsString('name="ServicePost[relations][post_items][]"', $post);
        self::assertStringContainsString('name="ServicePost[relations][author]"', $post);

        $item = (string) $this->http('GET', $this->url('service-item/' . $this->itemId . '/edit'))->getContent();
        self::assertStringContainsString('Статті послуги', $item, 'у послуги — зворотний бік зв\'язку статті');
        self::assertMatchesRegularExpression('~name="ServiceItem\[relations\]\[item_posts\]\[\]"[^>]*disabled~', $item, 'зворотний бік лише для читання');

        $district = (string) $this->http('GET', $this->url('service-district/' . $this->districtId . '/edit'))->getContent();
        self::assertStringContainsString('Зв\'язки', $district);
        self::assertStringContainsString('name="ServiceDistrict[relations][district_items][]"', $district);
        self::assertMatchesRegularExpression('~name="ServiceDistrict\[relations\]\[district_cases\]\[\]"[^>]*disabled~', $district);

        $category = (string) $this->http('GET', $this->url('service-category/' . $this->categoryId . '/edit'))->getContent();
        self::assertStringNotContainsString('[relations]', $category, 'для розділу зв\'язків у конфігу нема');
    }

    public function testSavingPostFormWritesRelationsInSelectedOrder(): void
    {
        $this->login($this->adminHost, $this->adminEmail, $this->password);
        $other = $this->db()->fetchOne('SELECT id FROM service_item WHERE slug_uk = ? AND site_id = ?', ['hidden-' . $this->s, $this->siteId]);
        self::assertNotFalse($other);

        $url = $this->url('service-post/' . $this->postId . '/edit');
        $page = (string) $this->http('GET', $url)->getContent();
        $fields = self::formFields($page, 'ServicePost') + $this->selects($page, 'ServicePost');
        $fields = array_map(static fn (string $v): string => (string) preg_replace("/\r?\n/", "\r\n", $v), $fields);
        $params = self::nest($fields) + ['ea' => ['editForm' => ['btn' => 'saveAndReturn']]];
        $params['ServicePost']['relations']['post_items'] = [(string) $other, (string) $this->itemId];

        $response = $this->http('POST', $url, $params);
        self::assertTrue($response->isRedirect(), $response->getStatusCode() . ' ' . mb_substr(strip_tags((string) $response->getContent()), 0, 500));
        self::assertSame(
            [(int) $other, $this->itemId],
            array_map('intval', $this->db()->fetchFirstColumn("SELECT to_id FROM service_relation WHERE from_type = 'post' AND from_id = ? AND rel_key = 'post_items' ORDER BY position", [$this->postId])),
            'порядок вибору збережено',
        );
        self::assertSame(1, (int) $this->db()->fetchOne("SELECT is_primary FROM service_relation WHERE from_type = 'post' AND from_id = ? AND to_id = ?", [$this->postId, $other]), 'перший — основний');

        // зворотний бік видно на сторінці послуги
        $item = (string) $this->http('GET', $this->url('service-item/' . $this->itemId . '/edit'))->getContent();
        self::assertStringContainsString('Пост', $item);
    }

    private function url(string $path): string
    {
        return 'https://' . $this->adminHost . '/admin/' . $path;
    }

    /** Обрані значення <select> форми (formFields бере лише input/textarea). @return array<string, string> */
    private function selects(string $html, string $formName): array
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath = new \DOMXPath($doc);
        $out = [];
        foreach ($xpath->query('//select[@name]') ?: [] as $select) {
            \assert($select instanceof \DOMElement);
            $name = $select->getAttribute('name');
            if (!str_starts_with($name, $formName . '[') || str_ends_with($name, '[]') || str_contains($name, '[relations]')) {
                continue;
            }
            foreach ($xpath->query('.//option[@selected]', $select) ?: [] as $opt) {
                \assert($opt instanceof \DOMElement);
                $out[$name] = $opt->getAttribute('value');
            }
        }

        return $out;
    }
}

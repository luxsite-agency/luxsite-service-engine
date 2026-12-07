<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

use App\Entity\ServiceCity;
use App\Entity\ServiceSite;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Routing\Attribute\AsRoutingConditionService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Карти розділів (app.sitemap_sections) для сайту-довідника на сторінках app.pages: /sitemap.xml — індекс, далі
 * /sitemap-<розділ>.xml. Розділ: `under: [слаг]` — сторінки верхнього рівня з такими слагами й усе під ними; без `under` —
 * головна й решта сторінок; `image: <поле extra>` (і `caption`) — карта зображень: усі сторінки, де поле заповнене.
 * Правила ті самі, що в sitemap.xml: активні, не noindex, «у карті», видимі в місті — сама сторінка й предки. Каталогу,
 * районів і блогу в цих картах нема: сайт із ними лишає одну карту. Рядки йдуть з БД потоком, без сутностей і текстів.
 */
#[AsRoutingConditionService(alias: 'sitemap_sections')]
final class SitemapSections
{
    /** @var array<string, array{under: list<string>, image: ?string, caption: ?string}> */
    private readonly array $sections;
    private readonly string $locale;

    /**
     * @param array<mixed> $sections app.sitemap_sections
     * @param list<string> $locales  app.locales
     */
    public function __construct(
        private readonly Connection $db,
        #[Autowire('%app.sitemap_sections%')] array $sections = [],
        #[Autowire('%app.locales%')] array $locales = ['uk', 'ru'],
    ) {
        $this->sections = self::validated($sections, $locales);
        $this->locale = $locales[0];
    }

    /**
     * @param array<mixed> $sections
     * @param list<string> $locales
     *
     * @return array<string, array{under: list<string>, image: ?string, caption: ?string}>
     */
    public static function validated(array $sections, array $locales): array
    {
        if ($sections === []) {
            return [];
        }
        $fail = static fn (string $m): never => throw new \InvalidArgumentException('app.sitemap_sections: ' . $m);
        if (\count($locales) !== 1) {
            $fail('працює лише на сайті однією мовою (app.locales).');
        }
        $out = [];
        $taken = [];
        $rest = 0;
        foreach ($sections as $name => $d) {
            if (!\is_string($name) || preg_match('/^[a-z][a-z0-9-]{2,39}$/', $name) !== 1) {
                $fail(sprintf('ім’я розділу «%s» — від 3 символів: мала латиниця, цифри, дефіс.', (string) $name));
            }
            $d = (array) $d;
            if (($unknown = array_diff(array_keys($d), ['under', 'image', 'caption'])) !== []) {
                $fail(sprintf('%s — невідомий ключ %s (є under, image, caption).', $name, implode(', ', $unknown)));
            }
            $under = array_values(array_map(strval(...), (array) ($d['under'] ?? [])));
            foreach ($under as $slug) {
                if (isset($taken[$slug])) {
                    $fail(sprintf('сторінка «%s» у двох розділах.', $slug));
                }
                $taken[$slug] = true;
            }
            foreach (['image', 'caption'] as $key) {
                if (isset($d[$key]) && preg_match('/^[a-z0-9_]{1,40}$/', (string) $d[$key]) !== 1) {
                    $fail(sprintf('%s — %s: ключ поля extra, лише [a-z0-9_].', $name, $key));
                }
            }
            $rest += $under === [] && !isset($d['image']) ? 1 : 0;
            $out[$name] = ['under' => $under, 'image' => isset($d['image']) ? (string) $d['image'] : null, 'caption' => isset($d['caption']) ? (string) $d['caption'] : null];
        }
        if ($rest > 1) {
            $fail('розділ без under (головна й решта сторінок) може бути лише один.');
        }

        return $out;
    }

    public function enabled(): bool
    {
        return $this->sections !== [];
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->sections);
    }

    public function has(string $name): bool
    {
        return isset($this->sections[$name]);
    }

    public function isImages(string $name): bool
    {
        return $this->sections[$name]['image'] !== null;
    }

    /** Розділ, куди входить головна */
    public function hasHome(string $name): bool
    {
        return $this->sections[$name]['under'] === [] && !$this->isImages($name);
    }

    public function lastmod(string $name, ServiceSite $site, ServiceCity $city): ?string
    {
        [$sql, $params] = $this->query($name, $site, $city, 'MAX(DATE(COALESCE(p.updated_at, p.created_at)))');
        $date = $this->db->fetchOne($sql, $params);

        return \is_string($date) ? $date : null;
    }

    /** @return \Traversable<array{path: string, lastmod: ?string, image: ?string, caption: ?string}> */
    public function pages(string $name, ServiceSite $site, ServiceCity $city): \Traversable
    {
        $section = $this->sections[$name];
        $slug = fn (string $a): string => $this->slug($a);
        $extra = fn (?string $key): string => $key === null ? 'NULL' : sprintf("JSON_UNQUOTE(JSON_EXTRACT(p.extra, '$.%s.%s'))", $key, $this->locale);
        [$sql, $params] = $this->query($name, $site, $city, sprintf(
            "CONCAT_WS('/', %s, %s, %s) AS path, DATE(COALESCE(p.updated_at, p.created_at)) AS lastmod, %s AS image, %s AS caption",
            $slug('p2'), $slug('p1'), $slug('p'), $extra($section['image']), $extra($section['caption']),
        ));

        return $this->db->iterateAssociative($sql . ' ORDER BY p.position, p.id', $params);
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function query(string $name, ServiceSite $site, ServiceCity $city, string $select): array
    {
        $section = $this->sections[$name];
        $where = ['p.site_id = :site', 'p.in_sitemap = 1', "p.template <> 'folder'"];
        $params = ['site' => $site->getId(), 'city' => $city->getId()];
        foreach (['p', 'p1', 'p2'] as $a) {
            $live = "$a.active = 1 AND $a.noindex = 0 AND NOT EXISTS (SELECT 1 FROM service_page_hidden_city h WHERE h.service_page_id = $a.id AND h.service_city_id = :city)";
            $where[] = $a === 'p' ? $live : "($a.id IS NULL OR ($live))";
        }
        // сторінка без заголовка мовою сайту на ньому не існує (SiteLocales::has)
        if ($this->locale !== 'uk' && $this->locale !== 'ru') {
            $where[] = "p.title_{$this->locale} <> ''";
        }
        if ($section['image'] !== null) {
            $where[] = sprintf("JSON_UNQUOTE(JSON_EXTRACT(p.extra, '$.%s.%s')) <> ''", $section['image'], $this->locale);
        }
        $root = sprintf('COALESCE(%s, %s, %s)', $this->slug('p2'), $this->slug('p1'), $this->slug('p'));
        $under = $section['under'];
        $not = '';
        if ($under === [] && $section['image'] === null) {
            $under = array_merge(...array_values(array_column($this->sections, 'under')));
            $not = 'NOT ';
        }
        if ($under !== []) {
            $names = [];
            foreach ($under as $i => $slug) {
                $params['u' . $i] = $slug;
                $names[] = ':u' . $i;
            }
            $where[] = $root . ' ' . $not . 'IN (' . implode(', ', $names) . ')';
        }

        return [sprintf('SELECT %s FROM service_page p LEFT JOIN service_page p1 ON p1.id = p.parent_id LEFT JOIN service_page p2 ON p2.id = p1.parent_id WHERE %s', $select, implode(' AND ', $where)), $params];
    }

    /** Слаг мовою сайту: порожній свій = uk, як ServicePage::slug() */
    private function slug(string $alias): string
    {
        return $this->locale === 'uk' ? "$alias.slug_uk" : "COALESCE(NULLIF($alias.slug_{$this->locale}, ''), $alias.slug_uk)";
    }
}

<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

use App\Entity\ServicePage;
use App\Repository\ServicePageRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Граф JSON-LD сторінок app.pages і головної з паку (app.page_schema; порожній — вимкнено, рушій робить розмітку як раніше).
 * Порядок вузлів: BreadcrumbList, WebSite (головна), nodes паку, WebPage, pages.<slug> паку, FAQPage з <details><summary> тексту.
 * У рядках конфігу «{base}» — схема й хост запиту без слеша в кінці. Розмітка лишається зоною рушія: пак дає лише дані.
 */
final class PageSchema
{
    private const KEYS = ['locales', 'nodes', 'website', 'webpage', 'fields', 'home', 'crumbs_after_home', 'crumb_parent', 'faq_locales', 'pages'];

    /** @var array<string, mixed> */
    private array $config;

    /** @param array<string, mixed> $config */
    public function __construct(
        #[Autowire('%app.page_schema%')] array $config = [],
        private readonly ?UrlGeneratorInterface $urls = null,
        private readonly ?ServicePageRepository $pages = null,
        private readonly ?TranslatorInterface $translator = null,
        private readonly ?SiteLocales $siteLocales = null,
    ) {
        $this->config = self::validate($config);
    }

    public function enabled(): bool
    {
        return $this->config !== [];
    }

    /**
     * Вузли для сторінки ($page) або головної ($page = null).
     *
     * @return list<array<string, mixed>>
     */
    public function graph(?ServicePage $page, string $locale, string $url, string $name, ?string $description, string $base): array
    {
        if (!$this->enabled()) {
            return [];
        }
        $c = $this->config;
        $locales = $c['locales'] ?? [];
        $inGraph = $locales === [] || \in_array($locale, $locales, true);
        $faqLocales = $c['faq_locales'] ?? $locales;
        $nodes = [];
        if ($inGraph) {
            $nodes[] = $this->crumbs($page, $locale, $url);
            if ($page === null && isset($c['website'])) {
                $nodes[] = $c['website'];
            }
            foreach ($c['nodes'] ?? [] as $node) {
                $nodes[] = $node;
            }
            $nodes[] = $this->webPage($page, $locale, $url, $name, $description);
            foreach ($c['pages'][$page?->getSlugUk() ?? 'home'] ?? [] as $node) {
                $nodes[] = $node;
            }
        }
        if ($page !== null && ($faqLocales === [] || \in_array($locale, $faqLocales, true))) {
            $faq = self::faqFromHtml($page->loc('desc', $locale));
            if ($faq !== []) {
                $nodes[] = [
                    '@context' => 'https://schema.org',
                    '@type' => 'FAQPage',
                    'mainEntity' => array_map(static fn (array $qa): array => [
                        '@type' => 'Question',
                        'name' => $qa[0],
                        'acceptedAnswer' => ['@type' => 'Answer', 'text' => $qa[1]],
                    ], $faq),
                ];
            }
        }

        return self::withBase($nodes, rtrim($base, '/'));
    }

    /** Логічний батько сторінки для крихт (ключ extra з app.page_schema.crumb_parent = адреса батька мовою за замовчуванням) */
    public function crumbParent(ServicePage $page): ?ServicePage
    {
        $key = $this->config['crumb_parent'] ?? null;
        $site = $page->getSite();
        if ($key === null || $site === null || $this->pages === null) {
            return null;
        }
        $path = self::firstValue($page->getExtra()[$key] ?? null);
        if ($path === null) {
            return null;
        }
        $parent = $this->pages->findOneActiveByPath($site, trim($path, '/'), $this->siteLocales?->default() ?? 'uk');

        return $parent !== null && $parent->getId() !== $page->getId() ? $parent : null;
    }

    /**
     * Питання й відповіді з <details><summary>питання</summary>відповідь</details> у порядку тексту; текст без тегів,
     * сутності розкодовано, пробіли згорнуто. Порожнє питання чи відповідь — пропуск.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function faqFromHtml(?string $html): array
    {
        if ($html === null || !preg_match_all('~<details\b[^>]*>\s*<summary\b[^>]*>(.*?)</summary>(.*?)</details>~si', $html, $m, \PREG_SET_ORDER)) {
            return [];
        }
        $out = [];
        foreach ($m as [, $q, $a]) {
            $q = self::text($q);
            $a = self::text($a);
            if ($q !== '' && $a !== '') {
                $out[] = [$q, $a];
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function crumbs(?ServicePage $page, string $locale, string $url): array
    {
        $items = [['name' => $this->translator?->trans('common.breadcrumb_home', [], 'servicesite', $locale) ?? 'Home', 'item' => $this->url('sv_home', ['_locale' => $locale])]];
        foreach ($this->config['crumbs_after_home'] ?? [] as $crumb) {
            $name = $crumb['name'][$locale] ?? null;
            if (\is_string($name) && $name !== '') {
                $items[] = ['name' => $name, 'item' => '{base}' . $crumb['url']];
            }
        }
        if ($page !== null) {
            $parent = $this->crumbParent($page);
            $parentTitle = $parent?->loc('title', $locale);
            if ($parent !== null && $parentTitle !== null && $parentTitle !== '') {
                $items[] = ['name' => $parentTitle, 'item' => $this->url('sv_page', ['path' => $parent->path($locale), '_locale' => $locale])];
            }
            $items[] = ['name' => (string) $page->loc('title', $locale), 'item' => $url];
        }
        $list = [];
        foreach ($items as $i => $it) {
            $list[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $it['name'], 'item' => $it['item']];
        }

        return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $list];
    }

    /** @return array<string, mixed> */
    private function webPage(?ServicePage $page, string $locale, string $url, string $name, ?string $description): array
    {
        $wp = ['@context' => 'https://schema.org', '@type' => 'WebPage', 'name' => $name];
        if ($description !== null && trim($description) !== '') {
            $wp['description'] = trim(strip_tags($description));
        }
        $wp['url'] = $url;
        $wp['inLanguage'] = $this->siteLocales?->code($locale, 'schema') ?? $locale;
        if ($page === null) {
            // поля головної з конфігу перекривають name/description з <title>/meta (як fields на сторінках)
            $wp = array_replace($wp, $this->config['home'] ?? []);
        } else {
            foreach ($this->config['fields'] ?? [] as $field => $key) {
                $value = self::firstValue($page->getExtra()[$key] ?? null, $locale);
                if ($value !== null) {
                    $wp[$field] = $value;
                }
            }
        }

        return $wp + ($this->config['webpage'] ?? []);
    }

    /** @param array<string, mixed> $params */
    private function url(string $route, array $params): string
    {
        return $this->urls?->generate($route, $params, UrlGeneratorInterface::ABSOLUTE_URL) ?? '{base}/';
    }

    /** Значення extra мовою сторінки, інакше перше непорожнє (дата чи адреса однакові для всіх мов) */
    private static function firstValue(mixed $vals, ?string $locale = null): ?string
    {
        if (!\is_array($vals)) {
            return null;
        }
        if ($locale !== null && isset($vals[$locale]) && trim((string) $vals[$locale]) !== '') {
            return trim((string) $vals[$locale]);
        }
        foreach ($vals as $v) {
            if (\is_scalar($v) && trim((string) $v) !== '') {
                return trim((string) $v);
            }
        }

        return null;
    }

    private static function text(string $html): string
    {
        $text = html_entity_decode(strip_tags(preg_replace('~<(br|/p|/li|/div|/h\d)\b[^>]*>~i', '$0 ', $html) ?? $html), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('~\s+~u', ' ', str_replace("\u{a0}", ' ', $text)));
    }

    /**
     * @param list<array<string, mixed>> $nodes
     *
     * @return list<array<string, mixed>>
     */
    private static function withBase(array $nodes, string $base): array
    {
        array_walk_recursive($nodes, static function (mixed &$v) use ($base): void {
            if (\is_string($v) && str_contains($v, '{base}')) {
                $v = str_replace('{base}', $base, $v);
            }
        });

        return $nodes;
    }

    /**
     * @param array<string, mixed> $c
     *
     * @return array<string, mixed>
     */
    private static function validate(array $c): array
    {
        $fail = static fn (string $what): \InvalidArgumentException => new \InvalidArgumentException('app.page_schema: ' . $what);
        if ($unknown = array_diff(array_keys($c), self::KEYS)) {
            throw $fail('невідомі ключі ' . implode(', ', $unknown) . ' (є: ' . implode(', ', self::KEYS) . ')');
        }
        foreach (['locales', 'faq_locales'] as $k) {
            if (isset($c[$k]) && (!\is_array($c[$k]) || !array_is_list($c[$k]) || array_filter($c[$k], static fn ($l): bool => !\is_string($l)) !== [])) {
                throw $fail($k . ' — список мов');
            }
        }
        $isNodes = static fn (mixed $list): bool => \is_array($list) && array_is_list($list)
            && array_filter($list, static fn ($n): bool => !\is_array($n) || !isset($n['@type'])) === [];
        if (isset($c['nodes']) && !$isNodes($c['nodes'])) {
            throw $fail('nodes — список вузлів з @type');
        }
        foreach (['website', 'webpage', 'home'] as $k) {
            if (isset($c[$k]) && (!\is_array($c[$k]) || ($c[$k] !== [] && array_is_list($c[$k])))) {
                throw $fail($k . ' — мапа полів');
            }
        }
        if (isset($c['website']['@type']) === false && isset($c['website'])) {
            throw $fail('website — вузол з @type');
        }
        if (isset($c['fields']) && (!\is_array($c['fields']) || array_filter($c['fields'], static fn ($v): bool => !\is_string($v)) !== [])) {
            throw $fail('fields — мапа «поле WebPage: ключ extra сторінки» (дати, name, description)');
        }
        if (isset($c['crumb_parent']) && !\is_string($c['crumb_parent'])) {
            throw $fail('crumb_parent — ключ extra сторінки');
        }
        foreach ($c['crumbs_after_home'] ?? [] as $crumb) {
            if (!\is_array($crumb) || !\is_array($crumb['name'] ?? null) || !\is_string($crumb['url'] ?? null) || !str_starts_with($crumb['url'], '/')) {
                throw $fail('crumbs_after_home — список {name: {мова: назва}, url: /шлях}');
            }
        }
        if (isset($c['pages'])) {
            if (!\is_array($c['pages']) || ($c['pages'] !== [] && array_is_list($c['pages']))) {
                throw $fail('pages — мапа «слаг сторінки (home — головна): список вузлів»');
            }
            foreach ($c['pages'] as $slug => $nodes) {
                if (!$isNodes($nodes)) {
                    throw $fail('pages.' . $slug . ' — список вузлів з @type');
                }
            }
        }

        return $c;
    }
}

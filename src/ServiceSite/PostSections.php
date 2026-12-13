<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

use App\Entity\ServicePost;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Розділи статей (app.post_sections паку): кілька списків статей зі своїми адресами — новини, блог…
 *
 *   app.post_sections:
 *       news: { prefix: news }          # ключ розділу [a-z][a-z0-9-]*, до 32 символів => префікс адреси
 *       blog: { prefix: blog }
 *   app.post_section_default: news      # розділ статті без розділу (ServicePost.section = null); типово — перший ключ
 *
 * Не задано (типово) — один розділ з app.blog_prefix, як до розділів: розділ статті ігнорується, ключа нема (null).
 * Маршрути sv_blog, sv_blog_page, sv_blog_post мають параметр blog_section (префікс): вимога — усі префікси розділів,
 * типове значення — префікс типового розділу, тож path('sv_blog') і path('sv_blog_post', {slug}) у шаблонах паку
 * працюють як раніше (стаття іншого розділу за такою адресою відповість 301 на свою). Стаття, розділ якої пак прибрав,
 * живе в типовому.
 */
final class PostSections
{
    private const string KEY = '/^[a-z][a-z0-9-]{0,31}$/';
    private const string PREFIX = '/^[a-z0-9-]+$/';

    /** @var array<string, string> ключ => префікс */
    private readonly array $sections;
    private readonly ?string $default;

    /** @param array<array-key, mixed> $sections app.post_sections */
    public function __construct(
        #[Autowire('%app.post_sections%')]
        array $sections = [],
        #[Autowire('%app.post_section_default%')]
        ?string $default = null,
        #[Autowire('%app.blog_prefix%')]
        private readonly string $blogPrefix = 'blog',
    ) {
        $map = [];
        foreach ($sections as $key => $s) {
            $map[(string) $key] = (string) (\is_array($s) ? ($s['prefix'] ?? $key) : $s);
        }
        $this->sections = $map;
        $this->default = $map === [] ? null : ($default !== null && isset($map[$default]) ? $default : (string) array_key_first($map));
    }

    /**
     * Перевірка конфігу (Kernel::configureRoutes і validate паку — дзеркало в bin/site.d/_validate.py).
     *
     * @param array<array-key, mixed> $sections
     * @param list<string>            $locales  мови розгортання (префікси /ru/, /en/…)
     * @param list<string>            $reserved ще зайняті перші сегменти (калькулятор паку)
     */
    public static function validate(array $sections, ?string $default, array $locales, array $reserved = []): void
    {
        $taken = [...array_diff(CatalogUrls::RESERVED_SEGMENTS, ['blog', 'news']), ...$locales, ...$reserved];
        $seen = [];
        foreach ($sections as $key => $s) {
            $key = (string) $key;
            if (!preg_match(self::KEY, $key)) {
                throw new \InvalidArgumentException(sprintf('app.post_sections: ключ «%s» — латинська мала літера, далі [a-z0-9-], до 32 символів.', $key));
            }
            $prefix = (string) (\is_array($s) ? ($s['prefix'] ?? $key) : $s);
            if (!preg_match(self::PREFIX, $prefix)) {
                throw new \InvalidArgumentException(sprintf('app.post_sections.%s.prefix: сегмент [a-z0-9-] (news, blog…), отримано «%s».', $key, $prefix));
            }
            if (\in_array($prefix, $taken, true)) {
                throw new \InvalidArgumentException(sprintf('app.post_sections.%s.prefix: «%s» — зарезервований сегмент іншого розділу сайту чи мови.', $key, $prefix));
            }
            if (isset($seen[$prefix])) {
                throw new \InvalidArgumentException(sprintf('app.post_sections: префікс «%s» у розділів %s і %s — префікси мають бути різні.', $prefix, $seen[$prefix], $key));
            }
            $seen[$prefix] = $key;
        }
        if ($default !== null && $default !== '' && !\in_array($default, array_map('strval', array_keys($sections)), true)) {
            throw new \InvalidArgumentException(sprintf('app.post_section_default: «%s» — нема такого ключа в app.post_sections.', $default));
        }
    }

    public function enabled(): bool
    {
        return $this->sections !== [];
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->sections);
    }

    public function isKnown(?string $key): bool
    {
        return $key !== null && isset($this->sections[$key]);
    }

    public function defaultKey(): ?string
    {
        return $this->default;
    }

    public function defaultPrefix(): string
    {
        return $this->default !== null ? $this->sections[$this->default] : $this->blogPrefix;
    }

    /** @return list<string> */
    public function prefixes(): array
    {
        return $this->sections !== [] ? array_values($this->sections) : [$this->blogPrefix];
    }

    /** Вимога параметра blog_section маршрутів: префікси через | */
    public function requirement(): string
    {
        return implode('|', array_map(static fn (string $p): string => preg_quote($p, '#'), $this->prefixes()));
    }

    /** Ключ розділу за префіксом адреси; без розділів — null */
    public function keyForPrefix(string $prefix): ?string
    {
        $key = array_search($prefix, $this->sections, true);

        return $key === false ? null : (string) $key;
    }

    /** Префікс розділу; невідомий ключ чи null — типовий */
    public function prefixFor(?string $key): string
    {
        return $key !== null && isset($this->sections[$key]) ? $this->sections[$key] : $this->defaultPrefix();
    }

    /** Розділ статті: її власний, якщо пак його знає, інакше типовий; без розділів — null */
    public function keyOf(ServicePost $post): ?string
    {
        if ($this->sections === []) {
            return null;
        }

        return $this->isKnown($post->getSection()) ? $post->getSection() : $this->default;
    }

    public function prefixOf(ServicePost $post): string
    {
        return $this->prefixFor($this->keyOf($post));
    }

    /**
     * Умова вибірки статей розділу для ServicePostRepository; без розділів чи без ключа — null (усі статті).
     * Типовий розділ бере й статті без розділу, і статті з розділом, якого вже нема в паку.
     *
     * @return array{key: string, default: bool, others: list<string>}|null
     */
    public function filter(?string $key): ?array
    {
        if ($this->sections === [] || $key === null || !isset($this->sections[$key])) {
            return null;
        }

        return ['key' => $key, 'default' => $key === $this->default, 'others' => array_values(array_diff($this->keys(), [$this->default]))];
    }
}

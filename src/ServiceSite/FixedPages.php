<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

use App\ServiceSite\Redirect\RedirectPath;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class FixedPages extends AbstractExtension
{
    // blog — список, його сторінки й статті (сайт без статей); thanks — /thank-you/ (сайт без форм рушія: форми ведуть саме туди);
    // services, districts — індекси розділів /services/ і /districts/ (сайт без каталогу чи районів: перенесений довідник тощо)
    public const KEYS = ['faq', 'contacts', 'reviews', 'privacy', 'terms', 'about', 'services', 'districts', 'blog', 'thanks'];

    /** Перший сегмент адреси розділу (маршрут sv_<ключ>): false звільняє його для сторінок app.pages (CatalogUrls::reservedSegments).
     *  services і districts тут нема: під цими сегментами живуть сторінки послуг і районів, сегмент лишається зарезервованим. */
    public const SEGMENTS = ['faq' => 'faq', 'contacts' => 'contacts', 'reviews' => 'reviews', 'privacy' => 'privacy-policy', 'terms' => 'terms-of-service', 'about' => 'about'];

    /**
     * Сегменти вимкнених (false) розділів: маршрут розділу не збігається (Kernel::loadRoutes), адреса — вільна для сторінки.
     *
     * @param array<string, mixed> $pages app.fixed_pages
     * @return list<string>
     */
    public static function freedSegments(array $pages): array
    {
        return array_values(array_map(static fn (string $k): string => self::SEGMENTS[$k], array_keys(array_filter($pages, static fn ($v, $k): bool => $v === false && isset(self::SEGMENTS[$k]), \ARRAY_FILTER_USE_BOTH))));
    }

    /**
     * Адреса — індекс розділу (/services/, /districts/, з мовним префіксом чи без), який пак вимкнув (app.fixed_pages: false):
     * 404 на ній — так і задумано (bin/smoke.php не вважає це провалом релізу).
     *
     * @param array<string, mixed> $pages app.fixed_pages
     */
    public static function isOffSection(string $path, array $pages): bool
    {
        return preg_match('~^(?:/[a-z]{2})?/(services|districts)/$~', $path, $m) === 1 && ($pages[$m[1]] ?? true) === false;
    }

    public function __construct(
        private readonly SiteLocales $locales,
        private readonly UrlGeneratorInterface $urls,
        #[Autowire('%app.fixed_pages%')] private readonly array $pages = [],
    ) {
        foreach ($pages as $key => $value) {
            if (!in_array($key, self::KEYS, true) || (!is_bool($value) && (!is_string($value) || !str_starts_with($value, '/') || str_contains($value, '\\') || RedirectPath::normalizeTarget($value) === null))) {
                throw new \InvalidArgumentException('Invalid app.fixed_pages entry: ' . $key);
            }
        }
    }

    public function enabled(string $key): bool
    {
        return ($this->pages[$key] ?? true) === true;
    }

    public function path(string $key, ?string $locale = null): ?string
    {
        $value = $this->pages[$key] ?? true;
        $locale ??= $this->locales->current();
        if ($value === false) {
            return null;
        }
        if ($value === true) {
            // privacy/terms (#71): типовий текст рушія лише uk/ru — мовою без тексту бренду (en у [uk, ru, en]) посилання на основну мову
            if (\in_array($key, ['privacy', 'terms'], true) && ($site = $this->locales->currentSite()) !== null) {
                $locale = $this->locales->legalLocale($site, $key, $locale) ?? $this->locales->default();
            }

            return $this->urls->generate('sv_' . $key, ['_locale' => $locale]);
        }
        $target = RedirectPath::normalizeTarget($value);
        foreach (array_slice($this->locales->deployment(), 1) as $prefix) {
            if (str_starts_with($target, '/' . $prefix . '/') || $target === '/' . $prefix) {
                return $target;
            }
        }

        return ($locale === $this->locales->default() ? '' : '/' . $locale) . $target;
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('fixed_page_path', $this->path(...))];
    }
}

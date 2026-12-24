<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Services;

use App\Entity\ServiceAuthor;
use App\Entity\ServicePostCategory;
use App\Entity\ServicePostTag;
use App\Entity\ServiceSite;
use App\Repository\ServiceAuthorRepository;
use App\Repository\ServiceCityRepository;
use App\Repository\ServicePostCategoryRepository;
use App\Repository\ServicePostRepository;
use App\Repository\ServicePostTagRepository;
use App\ServiceSite\ServiceCityAware;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Блог сервісного сайту. priority+condition перекривають існуючий /blog
 * міських сайтів ТІЛЬКИ на сервісних хостах.
 */
final class BlogController extends AbstractController
{
    use ServiceCityAware;

    public function __construct(
        private readonly ServicePostRepository $posts,
        private readonly ServiceCityRepository $cities,
        private readonly ServicePostCategoryRepository $categories,
        private readonly ServiceAuthorRepository $authors,
        private readonly \App\ServiceSite\BrandSettings $brandSettings,
        private readonly ServicePostTagRepository $tags,
    ) {
    }

    #[Route(
        path: ['uk' => '/{_blog}/', 'ru' => '/ru/{_blog}/'],
        name: 'sv_blog',
        requirements: ['_blog' => '[a-z0-9-]+'],
        priority: 10,
        defaults: ['_blog' => '%app.blog_prefix%'],
        condition: "request.attributes.has('service_city') and params['_blog'] == service('brand_routes').blog(request)",
    )]
    public function index(Request $request): Response
    {
        return $this->list($request, 1);
    }

    /**
     * Сторінки списку з другої: /blog/page/2/. Сторінка 1 має єдину адресу /blog/ (301), за межами — 404.
     * Розмір сторінки — app.blog_per_page (пак; 0 = усі на одній). У sitemap лише /blog/.
     */
    #[Route(
        path: ['uk' => '/{_blog}/page/{page}/', 'ru' => '/ru/{_blog}/page/{page}/'],
        name: 'sv_blog_page',
        requirements: ['_blog' => '[a-z0-9-]+', 'page' => '[1-9]\\d*'],
        priority: 11,
        defaults: ['_blog' => '%app.blog_prefix%'],
        condition: "request.attributes.has('service_city') and params['_blog'] == service('brand_routes').blog(request)",
    )]
    public function page(Request $request, int $page): Response
    {
        if ($page === 1) {
            return $this->redirectToRoute('sv_blog', ['_locale' => $request->getLocale()], 301);
        }

        return $this->list($request, $page);
    }

    private function list(Request $request, int $page): Response
    {
        $site = $this->serviceSite($request);
        $city = $this->serviceCity($request);
        if ($site->isContent()) {
            return $this->contentList($request, $site, $page, null, null);
        }
        $perPage = max(0, $this->brandSettings->blogPerPage($site, (int) $this->getParameter('app.blog_per_page')));
        $total = $this->posts->countPublishedBySite($site, $request->getLocale());
        $pages = $perPage > 0 ? max(1, (int) ceil($total / $perPage)) : 1;
        if ($page > $pages) {
            throw $this->createNotFoundException('Такої сторінки блогу немає.');
        }
        $altUrls = $this->withPage(
            $page === 1 ? $this->altUrls('sv_blog') : $this->altUrls('sv_blog_page', ['page' => (string) $page]),
            $request->getLocale(),
            $page,
            $perPage,
            fn (string $l): int => $this->posts->countPublishedBySite($site, $l),
        );

        return $this->render('services/blog/index.html.twig', [
            'site' => $site,
            'city' => $city,
            'posts' => $this->posts->findPublishedBySitePage($site, $page, $perPage, $request->getLocale()),
            'page' => $page,
            'pages' => $pages,
            'altUrls' => $altUrls,
            // блог однаковий у всіх містах, тож canonical веде на апекс
            'canonicalUrls' => $this->apexUrls($altUrls, $city, $this->cities->findActiveApex($site)),
        ]);
    }

    #[Route(
        path: ['uk' => '/{_blog}/{slug}/', 'ru' => '/ru/{_blog}/{slug}/'],
        name: 'sv_blog_post',
        requirements: ['_blog' => '[a-z0-9-]+'],
        priority: 10,
        defaults: ['_blog' => '%app.blog_prefix%'],
        condition: "request.attributes.has('service_city') and params['_blog'] == service('brand_routes').blog(request)",
    )]
    public function show(Request $request, string $slug): Response
    {
        $site = $this->serviceSite($request);
        $post = $this->posts->findOnePublishedBySlug($site, $slug, $request->getLocale())
            ?? throw $this->createNotFoundException('Пост не знайдено.');

        $city = $this->serviceCity($request);
        // мовні версії — лише ті, якими стаття існує (hreflang і перемикач без 404)
        $altUrls = array_intersect_key(
            $this->altUrls('sv_blog_post', static fn (string $l): array => ['slug' => $post->slug($l) ?: '-']),
            array_flip(array_filter($this->container->get(\App\ServiceSite\SiteLocales::class)->enabled($site), $post->existsIn(...))),
        );

        // попередня (старіша) й наступна (новіша) стаття бренду мовою сторінки; немає — null (NewsLight)
        $adjacent = $this->posts->findAdjacent($site, $post, $request->getLocale());

        return $this->render($site->isContent() ? 'services/content/post.html.twig' : 'services/blog/show.html.twig', [
            'site' => $site,
            'city' => $city,
            'post' => $post,
            'prev_post' => $adjacent['prev'],
            'next_post' => $adjacent['next'],
            'related' => $site->isContent() ? $this->posts->findRelated($site, $post, $request->getLocale(), 3) : [],
            'altUrls' => $altUrls,
            'canonicalUrls' => $this->apexUrls($altUrls, $city, $this->cities->findActiveApex($site)),
        ]);
    }

    /** Рубрика контентного сайту: /<блог>/category/<slug>/ */
    #[Route(
        path: ['uk' => '/{_blog}/category/{slug}/', 'ru' => '/ru/{_blog}/category/{slug}/'],
        name: 'sv_blog_category',
        requirements: ['_blog' => '[a-z0-9-]+', 'slug' => '[a-z0-9-]+'],
        priority: 11,
        defaults: ['_blog' => '%app.blog_prefix%'],
        condition: "request.attributes.has('service_city') and params['_blog'] == service('brand_routes').blog(request)",
    )]
    public function category(Request $request, string $slug): Response
    {
        // бренд з рубриками від кореня: стара адреса /<блог>/category/<slug>/ — один 301 на /<slug>/ (BrandRouter); лише для
        // активної рубрики — адреса вимкненої віддає 404, щоб спрацювало правило редиректу (рев'ю #36)
        if ($this->brandSettings->categoryRoot($this->serviceSite($request))) {
            $this->requireCategory($request, $slug);

            return $this->redirectToRoute('sv_blog_category', ['slug' => $slug, '_locale' => $request->getLocale()], 301);
        }

        return $this->categoryPage($request, $slug, 1);
    }

    /**
     * Рубрика від кореня: /<slug>/ (app.brands.<slug>.category_url: root, 24.10.2026). Умова — у бренду є активна рубрика
     * з таким slug, не зайнятим фіксованим розділом (BrandRoutes::rootCategory); інакше роутер іде далі (legacy-301 чи 404).
     */
    #[Route(
        path: ['uk' => '/{slug}/', 'ru' => '/ru/{slug}/'],
        name: 'sv_blog_category_root',
        requirements: ['slug' => '[a-z0-9-]+'],
        priority: 1,
        condition: "request.attributes.has('service_city') and service('brand_routes').rootCategory(request, params)",
    )]
    public function categoryRoot(Request $request, string $slug): Response
    {
        return $this->categoryPage($request, $slug, 1);
    }

    #[Route(
        path: ['uk' => '/{slug}/page/{page}/', 'ru' => '/ru/{slug}/page/{page}/'],
        name: 'sv_blog_category_root_page',
        requirements: ['slug' => '[a-z0-9-]+', 'page' => '[1-9]\\d*'],
        priority: 1,
        condition: "request.attributes.has('service_city') and service('brand_routes').rootCategory(request, params)",
    )]
    public function categoryRootPaged(Request $request, string $slug, int $page): Response
    {
        if ($page === 1) {
            return $this->redirectToRoute('sv_blog_category', ['slug' => $slug, '_locale' => $request->getLocale()], 301);
        }

        return $this->categoryPage($request, $slug, $page);
    }

    #[Route(
        path: ['uk' => '/{_blog}/category/{slug}/page/{page}/', 'ru' => '/ru/{_blog}/category/{slug}/page/{page}/'],
        name: 'sv_blog_category_page',
        requirements: ['_blog' => '[a-z0-9-]+', 'slug' => '[a-z0-9-]+', 'page' => '[1-9]\\d*'],
        priority: 12,
        defaults: ['_blog' => '%app.blog_prefix%'],
        condition: "request.attributes.has('service_city') and params['_blog'] == service('brand_routes').blog(request)",
    )]
    public function categoryPaged(Request $request, string $slug, int $page): Response
    {
        if ($page === 1 || $this->brandSettings->categoryRoot($this->serviceSite($request))) {
            $this->requireCategory($request, $slug);
            $params = ['slug' => $slug, '_locale' => $request->getLocale()];

            return $this->redirectToRoute($page === 1 ? 'sv_blog_category' : 'sv_blog_category_page', $page === 1 ? $params : $params + ['page' => $page], 301);
        }

        return $this->categoryPage($request, $slug, $page);
    }

    /**
     * Тег контентного сайту: /<блог>/tag/<slug>/ (24.10.2026, люди з прямою мовою від студії). Адреса однакова й при
     * рубриках від кореня. Індексується з ServicePostTag::INDEX_MIN_POSTS статей мовою сторінки (з першої), без статей — noindex, follow.
     */
    #[Route(
        path: ['uk' => '/{_blog}/tag/{slug}/', 'ru' => '/ru/{_blog}/tag/{slug}/'],
        name: 'sv_blog_tag',
        requirements: ['_blog' => '[a-z0-9-]+', 'slug' => '[a-z0-9-]+'],
        priority: 11,
        defaults: ['_blog' => '%app.blog_prefix%'],
        condition: "request.attributes.has('service_city') and params['_blog'] == service('brand_routes').blog(request)",
    )]
    public function tag(Request $request, string $slug): Response
    {
        return $this->tagPage($request, $slug, 1);
    }

    #[Route(
        path: ['uk' => '/{_blog}/tag/{slug}/page/{page}/', 'ru' => '/ru/{_blog}/tag/{slug}/page/{page}/'],
        name: 'sv_blog_tag_page',
        requirements: ['_blog' => '[a-z0-9-]+', 'slug' => '[a-z0-9-]+', 'page' => '[1-9]\\d*'],
        priority: 12,
        defaults: ['_blog' => '%app.blog_prefix%'],
        condition: "request.attributes.has('service_city') and params['_blog'] == service('brand_routes').blog(request)",
    )]
    public function tagPaged(Request $request, string $slug, int $page): Response
    {
        if ($page === 1) {
            return $this->redirectToRoute('sv_blog_tag', ['slug' => $slug, '_locale' => $request->getLocale()], 301);
        }

        return $this->tagPage($request, $slug, $page);
    }

    /**
     * Пошук по блогу контентного сайту: /search/?q=<запит>[&page=N] (з префіксом мови, де він є). Шукає опубліковані статті
     * бренду мовою сторінки за заголовком, вступом і текстом (усі слова запиту); сторінки — ?page=, розмір — app.blog_per_page.
     * Видачу не індексуємо: noindex, follow, у sitemap немає; Disallow у robots.txt не ставимо, щоб noindex прочитався.
     * Шаблон — services/content/list.html.twig (змінні query, posts, total).
     */
    #[Route(
        path: ['uk' => '/search/', 'ru' => '/ru/search/'],
        name: 'sv_blog_search',
        priority: 11,
        condition: "request.attributes.has('service_city')",
    )]
    public function search(Request $request): Response
    {
        $site = $this->serviceSite($request);
        $locale = $request->getLocale();
        $query = $request->query->get('q', '');
        $query = \is_string($query) ? trim((string) preg_replace('/\s+/u', ' ', mb_substr($query, 0, ServicePostRepository::SEARCH_MAX_LENGTH))) : '';
        $page = max(1, $request->query->getInt('page', 1));
        $perPage = max(0, $this->brandSettings->blogPerPage($site, (int) $this->getParameter('app.blog_per_page')));
        $total = $this->posts->countSearch($site, $locale, $query);
        $pages = $perPage > 0 ? max(1, (int) ceil($total / $perPage)) : 1;
        if ($page > $pages) {
            throw $this->createNotFoundException('Такої сторінки пошуку немає.');
        }
        $city = $this->serviceCity($request);
        $altUrls = $this->altUrls('sv_blog_search', $query !== '' ? ['q' => $query] : []);

        return $this->render('services/content/list.html.twig', [
            'site' => $site,
            'city' => $city,
            'posts' => $this->posts->findSearch($site, $locale, $query, $page, $perPage),
            'category' => null,
            'author' => null,
            'tag' => null,
            'query' => $query,
            'total' => $total,
            'noindex' => true,
            'categories' => $this->categories->findActiveBySite($site, $locale),
            'page' => $page,
            'pages' => $pages,
            'altUrls' => $altUrls,
            'canonicalUrls' => $this->apexUrls($altUrls, $city, $this->cities->findActiveApex($site)),
        ]);
    }

    /** Автор статей контентного сайту: /author/<slug>/ */
    #[Route(
        path: ['uk' => '/author/{slug}/', 'ru' => '/ru/author/{slug}/'],
        name: 'sv_author',
        requirements: ['slug' => '[a-z0-9-]+'],
        priority: 10,
        condition: "request.attributes.has('service_city')",
    )]
    public function author(Request $request, string $slug): Response
    {
        $site = $this->serviceSite($request);
        $author = $this->authors->findOneActiveBySlug($site, $slug) ?? throw $this->createNotFoundException('Автора не знайдено.');

        return $this->contentList($request, $site, 1, null, $author);
    }

    private function categoryPage(Request $request, string $slug, int $page): Response
    {
        return $this->contentList($request, $this->serviceSite($request), $page, $this->requireCategory($request, $slug), null);
    }

    /** Активна рубрика за слагом мови сторінки; нема (чи вимкнена) — 404 */
    private function requireCategory(Request $request, string $slug): ServicePostCategory
    {
        return $this->categories->findOneActiveBySlug($this->serviceSite($request), $slug, $request->getLocale())
            ?? throw $this->createNotFoundException('Рубрику не знайдено.');
    }

    private function tagPage(Request $request, string $slug, int $page): Response
    {
        $site = $this->serviceSite($request);
        $tag = $this->tags->findOneActiveBySlug($site, $slug, $request->getLocale())
            ?? throw $this->createNotFoundException('Тег не знайдено.');

        return $this->contentList($request, $site, $page, null, null, $tag);
    }

    /**
     * Список статей контентного сайту: увесь блог, рубрика, тег або автор (усі статті автора — однією сторінкою).
     * Canonical — на апекс, як і у блогу сервісного сайту.
     */
    private function contentList(Request $request, ServiceSite $site, int $page, ?ServicePostCategory $category, ?ServiceAuthor $author, ?ServicePostTag $tag = null): Response
    {
        $city = $this->serviceCity($request);
        $locale = $request->getLocale();
        $perPage = $author !== null ? 0 : max(0, $this->brandSettings->blogPerPage($site, (int) $this->getParameter('app.blog_per_page')));
        $total = $this->posts->countPublishedFiltered($site, $locale, $category, $author, $tag);
        $pages = $perPage > 0 ? max(1, (int) ceil($total / $perPage)) : 1;
        if ($page > $pages) {
            throw $this->createNotFoundException('Такої сторінки немає.');
        }
        if ($tag !== null) {
            $altUrls = $page === 1
                ? $this->altUrls('sv_blog_tag', static fn (string $l): array => ['slug' => $tag->slug($l) ?: '-'])
                : $this->altUrls('sv_blog_tag_page', static fn (string $l): array => ['slug' => $tag->slug($l) ?: '-', 'page' => (string) $page]);
            // інші мови — лише ті, де тег індексується (як у sitemap) і є ця сторінка списку; поточна мова — завжди (canonical)
            $altUrls = array_intersect_key($altUrls, array_flip(array_filter(array_keys($altUrls), function (string $l) use ($site, $tag, $locale, $page, $perPage): bool {
                if (!$tag->existsIn($l)) {
                    return false;
                }
                if ($l === $locale) {
                    return true;
                }
                $n = $this->posts->countPublishedFiltered($site, $l, null, null, $tag);

                return $n >= ServicePostTag::INDEX_MIN_POSTS && ($perPage <= 0 || $page <= (int) ceil($n / $perPage));
            })));
        } elseif ($category !== null) {
            $altUrls = $page === 1
                ? $this->altUrls('sv_blog_category', static fn (string $l): array => ['slug' => $category->slug($l) ?: '-'])
                : $this->altUrls('sv_blog_category_page', static fn (string $l): array => ['slug' => $category->slug($l) ?: '-', 'page' => (string) $page]);
            $altUrls = array_intersect_key($altUrls, array_flip(array_filter(array_keys($altUrls), $category->existsIn(...))));
            $altUrls = $this->withPage($altUrls, $locale, $page, $perPage, fn (string $l): int => $this->posts->countPublishedFiltered($site, $l, $category, null));
        } elseif ($author !== null) {
            $altUrls = $this->withPage(
                $this->altUrls('sv_author', ['slug' => $author->getSlug()]),
                $locale,
                $page,
                $perPage,
                fn (string $l): int => $this->posts->countPublishedFiltered($site, $l, null, $author),
            );
        } else {
            $altUrls = $this->withPage(
                $page === 1 ? $this->altUrls('sv_blog') : $this->altUrls('sv_blog_page', ['page' => (string) $page]),
                $locale,
                $page,
                $perPage,
                fn (string $l): int => $this->posts->countPublishedFiltered($site, $l, null, null),
            );
        }

        return $this->render('services/content/list.html.twig', [
            'site' => $site,
            'city' => $city,
            'posts' => $this->posts->findPublishedFiltered($site, $locale, $category, $author, $page, $perPage, $tag),
            'category' => $category,
            'author' => $author,
            'tag' => $tag,
            // тег без статей мовою сторінки (менше INDEX_MIN_POSTS) — порожня сторінка: noindex, follow
            'noindex' => $tag !== null && $total < ServicePostTag::INDEX_MIN_POSTS,
            'categories' => $this->categories->findActiveBySite($site, $locale),
            'page' => $page,
            'pages' => $pages,
            'altUrls' => $altUrls,
            'canonicalUrls' => $this->apexUrls($altUrls, $city, $this->cities->findActiveApex($site)),
        ]);
    }

    /**
     * hreflang і перемикач сторінки N списку — лише мовами, де ця сторінка є (статей різними мовами різна кількість;
     * без жодної статті мовою немає й першої); $perPage <= 0 — усе однією сторінкою. Поточна мова лишається завжди
     * (canonical).
     *
     * @param array<string, string> $altUrls
     * @param \Closure(string): int  $count
     *
     * @return array<string, string>
     */
    private function withPage(array $altUrls, string $locale, int $page, int $perPage, \Closure $count): array
    {
        return array_filter(
            $altUrls,
            static fn (string $l): bool => $l === $locale || $page <= ($perPage > 0 ? (int) ceil($count($l) / $perPage) : min(1, $count($l))),
            \ARRAY_FILTER_USE_KEY,
        );
    }
}

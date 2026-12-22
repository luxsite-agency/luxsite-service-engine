<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Services;

use App\Repository\ServiceCityRepository;
use App\Repository\ServicePostRepository;
use App\ServiceSite\PostSections;
use App\ServiceSite\ServiceCityAware;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Блог сервісного сайту. priority+condition перекривають існуючий /blog
 * міських сайтів ТІЛЬКИ на сервісних хостах.
 *
 * Перший сегмент адреси — параметр blog_section (префікс розділу статей, PostSections): без app.post_sections — лише
 * app.blog_prefix, як було; з розділами — префікс кожного розділу, список і пагінація — свої, стаття під префіксом
 * чужого розділу — 301 на свою адресу.
 */
final class BlogController extends AbstractController
{
    use ServiceCityAware;

    public function __construct(
        private readonly ServicePostRepository $posts,
        private readonly ServiceCityRepository $cities,
        private readonly PostSections $sections,
    ) {
    }

    #[Route(
        path: ['uk' => '/{blog_section}/', 'ru' => '/ru/{blog_section}/'],
        name: 'sv_blog',
        requirements: ['blog_section' => '%app.post_prefix_requirement%'],
        defaults: ['blog_section' => '%app.post_prefix_default%'],
        priority: 10,
        condition: "request.attributes.has('service_city')",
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
        path: ['uk' => '/{blog_section}/page/{page}/', 'ru' => '/ru/{blog_section}/page/{page}/'],
        name: 'sv_blog_page',
        requirements: ['page' => '[1-9]\\d*', 'blog_section' => '%app.post_prefix_requirement%'],
        defaults: ['blog_section' => '%app.post_prefix_default%'],
        priority: 11,
        condition: "request.attributes.has('service_city')",
    )]
    public function page(Request $request, int $page): Response
    {
        if ($page === 1) {
            return $this->redirectToRoute('sv_blog', ['_locale' => $request->getLocale(), 'blog_section' => $this->prefix($request)], 301);
        }

        return $this->list($request, $page);
    }

    private function list(Request $request, int $page): Response
    {
        $site = $this->serviceSite($request);
        $city = $this->serviceCity($request);
        $prefix = $this->prefix($request);
        $key = $this->sections->keyForPrefix($prefix);
        $filter = $this->sections->filter($key);
        $perPage = max(0, (int) $this->getParameter('app.blog_per_page'));
        $total = $this->posts->countPublishedBySite($site, $request->getLocale(), $filter);
        $pages = $perPage > 0 ? max(1, (int) ceil($total / $perPage)) : 1;
        if ($page > $pages) {
            throw $this->createNotFoundException('Такої сторінки блогу немає.');
        }
        $params = function (string $l) use ($site, $page, $perPage, $total, $filter, $prefix): ?array {
            $count = $this->posts->countPublishedBySite($site, $l, $filter);
            // порожній блог поточною мовою (стор. 1): адреси всіма мовами, як до мов розгортання — canonical, hreflang, перемикач
            if ($count === 0 && $total === 0 && $page === 1) {
                return ['blog_section' => $prefix];
            }
            if ($count === 0 || ($perPage > 0 && $page > (int) ceil($count / $perPage))) {
                return null;
            }

            return ['blog_section' => $prefix] + ($page === 1 ? [] : ['page' => (string) $page]);
        };
        $altUrls = $this->altUrls($page === 1 ? 'sv_blog' : 'sv_blog_page', $params);

        return $this->render('services/blog/index.html.twig', [
            'site' => $site,
            'city' => $city,
            'posts' => $this->posts->findPublishedBySitePage($site, $page, $perPage, $request->getLocale(), $filter),
            // розділ статей для шаблону: key (null без app.post_sections), prefix, has_posts — пак малює свої заголовки й крихти
            'section' => $this->sectionView($key, $prefix, $total > 0),
            'page' => $page,
            'pages' => $pages,
            'altUrls' => $altUrls,
            // блог однаковий у всіх містах, тож canonical веде на апекс
            'canonicalUrls' => $this->apexUrls($altUrls, $city, $this->cities->findActiveApex($site)),
        ]);
    }

    #[Route(
        path: ['uk' => '/{blog_section}/{slug}/', 'ru' => '/ru/{blog_section}/{slug}/'],
        name: 'sv_blog_post',
        requirements: ['blog_section' => '%app.post_prefix_requirement%'],
        defaults: ['blog_section' => '%app.post_prefix_default%'],
        priority: 10,
        condition: "request.attributes.has('service_city')",
    )]
    public function show(Request $request, string $slug): Response
    {
        $site = $this->serviceSite($request);
        $post = $this->posts->findOnePublishedBySlug($site, $slug, $request->getLocale())
            ?? throw $this->createNotFoundException('Пост не знайдено.');
        // стаття живе лише під префіксом свого розділу; під чужим — 301 на свою адресу (та сама мова й хост міста)
        $prefix = $this->sections->prefixOf($post);
        if ($prefix !== $this->prefix($request)) {
            return $this->redirectToRoute('sv_blog_post', ['slug' => $slug, 'blog_section' => $prefix, '_locale' => $request->getLocale()], 301);
        }

        $city = $this->serviceCity($request);
        $altUrls = $this->altUrls('sv_blog_post', static fn (string $l): ?array => $post->existsIn($l) ? ['slug' => $post->slug($l), 'blog_section' => $prefix] : null);
        $key = $this->sections->keyOf($post);

        $response = $this->render('services/blog/show.html.twig', [
            'site' => $site,
            'city' => $city,
            'post' => $post,
            'section' => $this->sectionView($key, $prefix, true),
            'altUrls' => $altUrls,
            'canonicalUrls' => $this->apexUrls($altUrls, $city, $this->cities->findActiveApex($site)),
            'pageNoindex' => $post->isNoindex(),
        ]);
        if ($post->isNoindex()) {
            $response->headers->set('X-Robots-Tag', 'noindex, follow');
        }

        return $response;
    }

    private function prefix(Request $request): string
    {
        return (string) $request->attributes->get('blog_section', $this->sections->defaultPrefix());
    }

    /** @return array{key: ?string, prefix: string, has_posts: bool, default: bool} */
    private function sectionView(?string $key, string $prefix, bool $hasPosts): array
    {
        return ['key' => $key, 'prefix' => $prefix, 'has_posts' => $hasPosts, 'default' => $key === $this->sections->defaultKey()];
    }
}

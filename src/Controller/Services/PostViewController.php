<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Services;

use App\Repository\ServicePostRepository;
use App\ServiceSite\ServiceCityAware;
use App\ServiceSite\SiteLocales;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Маяк переглядів статті: POST /_/pv/<id>?l=<мова>. Сторінки статей кешує Cloudflare, тож лічильник у рендері недораховував
 * би; маяк (Twig sv_view_beacon) шле POST з браузера, а POST CDN не кешує. Рахується окремо кожна мова (колонки
 * ServicePost::views*). Ботів (за User-Agent) не рахуємо; один відвідувач (IP) дає один перегляд статті мовою за добу
 * (rate limiter post_view_visitor, стан у кеші, IP у відкритому вигляді не зберігається). У БД лише лічильник статті.
 */
final class PostViewController extends AbstractController
{
    use ServiceCityAware;

    private const BOT_UA = '/bot|crawl|spider|slurp|headless|lighthouse|preview|fetch|monitor|check|scan|curl|wget|python|java|go-http|httpclient|facebookexternalhit|embedly|pingdom|uptime|gtmetrix|semrush|ahrefs|mj12|petalbot|bytespider/i';

    public function __construct(
        private readonly ServicePostRepository $posts,
        private readonly SiteLocales $siteLocales,
        #[Autowire(service: 'limiter.post_view_visitor')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    #[Route(
        path: '/_/pv/{id}',
        name: 'sv_post_view',
        requirements: ['id' => '\d+'],
        methods: ['POST'],
        priority: 10,
        condition: "request.attributes.has('service_city')",
    )]
    public function hit(Request $request, int $id): Response
    {
        $noContent = static fn (): Response => new Response('', Response::HTTP_NO_CONTENT, ['Cache-Control' => 'no-store']);
        $ua = (string) $request->headers->get('User-Agent', '');
        if ($ua === '' || preg_match(self::BOT_UA, $ua) === 1) {
            return $noContent();
        }
        $site = $this->serviceSite($request);
        $locale = (string) $request->query->get('l', '');
        if (!\in_array($locale, $this->siteLocales->enabled($site), true)) {
            return $noContent();
        }
        $post = $this->posts->findOnePublishedById($site, $id);
        if ($post === null || !$post->existsIn($locale)) {
            return $noContent();
        }
        if ($this->limiter->create($id . '|' . $locale . '|' . $request->getClientIp())->consume()->isAccepted()) {
            $this->posts->hit($id, $locale);
        }

        return $noContent();
    }
}

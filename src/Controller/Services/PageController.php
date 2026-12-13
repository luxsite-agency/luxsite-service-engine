<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Services;

use App\Repository\ServiceCityRepository;
use App\Repository\ServiceReviewRepository;
use App\Repository\ServiceTeamMemberRepository;
use App\ServiceSite\ServiceCityAware;
use App\ServiceSite\SiteLocales;
use App\Settings\SiteSettingKeys;
use App\Settings\SiteSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Статичні сторінки сервісного сайту: /about/ (текст бренду), /faq/ (FAQ міста),
 * /contacts/ (контакти міста + форма), /reviews/ (всі відгуки міста).
 */
final class PageController extends AbstractController
{
    use ServiceCityAware;

    public function __construct(
        private readonly \App\ServiceSite\FixedPages $fixedPages,
        private readonly ServiceCityRepository $cityRepo,
        private readonly ServiceReviewRepository $reviews,
        private readonly \App\ServiceSite\ReviewsRating $reviewsRating,
        private readonly ServiceTeamMemberRepository $team,
        private readonly SiteSettings $settings,
    ) {
    }

    #[Route(
        path: ['uk' => '/about/', 'ru' => '/ru/about/'],
        name: 'sv_about',
        priority: 10,
        condition: "request.attributes.has('service_city')",
    )]
    public function about(Request $request): Response
    {
        if (!$this->fixedPages->enabled('about')) {
            $target = $this->fixedPages->path('about');
            return $target === null ? throw $this->createNotFoundException() : $this->redirect(\App\ServiceSite\Redirect\RedirectPath::encode($target), 301);
        }
        $site = $this->serviceSite($request);
        $city = $this->serviceCity($request);
        // сторінка прихована, поки нема тексту «Про нас» мовою сторінки — ні спільного (site), ні міського (city)
        if ($site->aboutFor($request->getLocale()) === null && $city->aboutFor($request->getLocale()) === null) {
            throw $this->createNotFoundException('Сторінку ще не наповнено.');
        }

        return $this->render('services/page/about.html.twig', [
            'site' => $site,
            'city' => $city,
            'team' => $this->teamFor('about', $city),
            'altUrls' => $this->altUrls('sv_about', static fn (string $l): ?array => $site->aboutFor($l) !== null || $city->aboutFor($l) !== null ? [] : null),
        ]);
    }

    #[Route(
        path: ['uk' => '/faq/', 'ru' => '/ru/faq/'],
        name: 'sv_faq',
        priority: 10,
        condition: "request.attributes.has('service_city')",
    )]
    public function faq(Request $request): Response
    {
        if (!$this->fixedPages->enabled('faq')) {
            $target = $this->fixedPages->path('faq');
            return $target === null ? throw $this->createNotFoundException() : $this->redirect(\App\ServiceSite\Redirect\RedirectPath::encode($target), 301);
        }
        return $this->render('services/page/faq.html.twig', [
            'site' => $this->serviceSite($request),
            'city' => $this->serviceCity($request),
            'altUrls' => $this->altUrls('sv_faq'),
        ]);
    }

    /** Сторінка-підтвердження після заявки (noindex; ціль конверсії для GTM) */
    #[Route(
        path: ['uk' => '/thank-you/', 'ru' => '/ru/thank-you/'],
        name: 'sv_thanks',
        priority: 10,
        condition: "request.attributes.has('service_city')",
    )]
    public function thanks(Request $request): Response
    {
        // послуга й контекст заявки (LeadController, флеш lead_meta) — у dataLayer; нема — подія як була
        $meta = $request->hasSession() ? ($request->getSession()->getFlashBag()->get('lead_meta')[0] ?? []) : [];
        $meta = \is_array($meta) ? array_intersect_key($meta, ['service' => 1, 'context' => 1]) : [];
        $site = $this->serviceSite($request);
        // місто розділу апекса (флеш lead_city з LeadController): лише активне місто цього ж сайту
        $leadCity = null;
        $leadCityId = $request->hasSession() ? ($request->getSession()->getFlashBag()->get('lead_city')[0] ?? null) : null;
        if (\is_int($leadCityId)) {
            $found = $this->cityRepo->find($leadCityId);
            $leadCity = $found !== null && $found->isActive() && $found->getSite()?->getId() === $site->getId() ? $found : null;
        }

        return $this->render('services/page/thanks.html.twig', [
            'site' => $site,
            'city' => $this->serviceCity($request),
            'leadCity' => $leadCity,
            'leadMeta' => array_filter($meta, static fn ($v): bool => \is_string($v) && $v !== ''),
            'altUrls' => $this->altUrls('sv_thanks'),
        ]);
    }

    #[Route(
        path: ['uk' => '/contacts/', 'ru' => '/ru/contacts/'],
        name: 'sv_contacts',
        priority: 10,
        condition: "request.attributes.has('service_city')",
    )]
    public function contacts(Request $request): Response
    {
        if (!$this->fixedPages->enabled('contacts')) {
            $target = $this->fixedPages->path('contacts');
            return $target === null ? throw $this->createNotFoundException() : $this->redirect(\App\ServiceSite\Redirect\RedirectPath::encode($target), 301);
        }
        $city = $this->serviceCity($request);

        return $this->render('services/page/contacts.html.twig', [
            'site' => $this->serviceSite($request),
            'city' => $city,
            'team' => $this->teamFor('contacts', $city),
            'altUrls' => $this->altUrls('sv_contacts'),
        ]);
    }

    #[Route(
        path: ['uk' => '/reviews/', 'ru' => '/ru/reviews/'],
        name: 'sv_reviews',
        priority: 10,
        condition: "request.attributes.has('service_city')",
    )]
    public function reviews(Request $request): Response
    {
        if (!$this->fixedPages->enabled('reviews')) {
            $target = $this->fixedPages->path('reviews');
            return $target === null ? throw $this->createNotFoundException() : $this->redirect(\App\ServiceSite\Redirect\RedirectPath::encode($target), 301);
        }
        $city = $this->serviceCity($request);
        $noindex = $this->settings->getBool($this->serviceSite($request), SiteSettingKeys::NOINDEX_REVIEWS);

        $response = $this->render('services/page/reviews.html.twig', [
            'site' => $this->serviceSite($request),
            'pageNoindex' => $noindex,
            'city' => $city,
            'reviews' => $this->reviews->findActiveByCity($city, 100),
            // загальна оцінка (рядок + aggregateRating): з віджета gbp-manager, якщо підключений, інакше власна (ReviewsRating)
            'reviewsAggregate' => $this->reviewsRating->aggregate($city, true),
            // токен віджета gbp-manager для цього міста (app.gbp_reviews.cities[slug] або спільний); порожньо — форма й список рушія
            'gbpToken' => $this->reviewsRating->gbpToken($city),
            'altUrls' => $this->altUrls('sv_reviews'),
        ]);
        // заголовок — щоб працювало й з паком, що перекриває base.html.twig без pageNoindex
        if ($noindex) {
            $response->headers->set('X-Robots-Tag', 'noindex, follow');
        }

        return $response;
    }

    /** Політика конфіденційності: обовязкова для Google OAuth і форм заявок. */
    #[Route(
        path: ['uk' => '/privacy-policy/', 'ru' => '/ru/privacy-policy/'],
        name: 'sv_privacy',
        priority: 10,
        condition: "request.attributes.has('service_city')",
    )]
    public function privacy(Request $request): Response
    {
        if (!$this->fixedPages->enabled('privacy')) {
            $target = $this->fixedPages->path('privacy');
            return $target === null ? throw $this->createNotFoundException() : $this->redirect(\App\ServiceSite\Redirect\RedirectPath::encode($target), 301);
        }
        return $this->legal($request, 'privacy', 'sv_privacy');
    }

    /** Умови надання послуг (публічна оферта). */
    #[Route(
        path: ['uk' => '/terms-of-service/', 'ru' => '/ru/terms-of-service/'],
        name: 'sv_terms',
        priority: 10,
        condition: "request.attributes.has('service_city')",
    )]
    public function terms(Request $request): Response
    {
        if (!$this->fixedPages->enabled('terms')) {
            $target = $this->fixedPages->path('terms');
            return $target === null ? throw $this->createNotFoundException() : $this->redirect(\App\ServiceSite\Redirect\RedirectPath::encode($target), 301);
        }
        return $this->legal($request, 'terms', 'sv_terms');
    }

    /**
     * Спільний рендер юридичних сторінок: текст живе в бренді (ServiceSite, адмінка);
     * поки поле порожнє - типовий текст рушія (services/page/privacy|terms.html.twig,
     * типовий для перших сайтів), щоб сторінка і посилання у футері були завжди.
     */
    private function legal(Request $request, string $field, string $route): Response
    {
        $site = $this->serviceSite($request);
        $city = $this->serviceCity($request);
        // текст однаковий на всіх хостах: на неапексних містах — noindex, follow (пак: app.legal_noindex_cities). Заголовок
        // X-Robots-Tag — щоб працювало й з паком/живою темою, що перекриває base.html.twig без pageNoindex.
        $noindex = $this->legalNoindex($city) || ($route === 'sv_terms' && $this->settings->getBool($site, SiteSettingKeys::NOINDEX_TERMS));
        // en у [uk, ru, en] без власного тексту бренду — 404: типовий текст рушія лише uk/ru
        $locales = $this->container->get(SiteLocales::class);
        if ($locales->legalLocale($site, $field, $request->getLocale()) === null) {
            throw $this->createNotFoundException('Сторінки цією мовою нема.');
        }
        $legalUrls = $this->altUrls($route, static fn (string $l): ?array => $locales->legalLocale($site, $field, $l) !== null ? [] : null);
        $text = $site->loc($field, $request->getLocale());
        if ($text === null || trim($text) === '') {
            $response = $this->render('services/page/' . $field . '.html.twig', [
                'site' => $site,
                'city' => $city,
                'altUrls' => $legalUrls,
                'pageNoindex' => $noindex,
            ]);
        } else {
            $response = $this->render('services/page/legal.html.twig', [
                'site' => $site,
                'city' => $city,
                'heading' => 'nav.' . $field,
                'text' => $text,
                'altUrls' => $legalUrls,
                'pageNoindex' => $noindex,
            ]);
        }
        if ($noindex) {
            $response->headers->set('X-Robots-Tag', 'noindex, follow');
        }

        return $response;
    }

    /** Юридична сторінка поза індексом: пак увімкнув app.legal_noindex_cities і це не апекс (сайт без активного апексу — ні). */
    private function legalNoindex(\App\Entity\ServiceCity $city): bool
    {
        if (!$this->getParameter('app.legal_noindex_cities')) {
            return false;
        }
        $apex = $this->cityRepo->findActiveApex($city->getSite());

        return $apex !== null && $apex->getId() !== $city->getId();
    }

    /**
     * Команда міста для сторінки, якщо пак її там показує (app.team_pages: [about] типово; about|contacts).
     * Правило власника 11.10.2026: команда — на «Про нас»; до того (01.09) блок жив лише на контактах.
     *
     * @return \App\Entity\ServiceTeamMember[]
     */
    private function teamFor(string $page, \App\Entity\ServiceCity $city): array
    {
        $pages = array_map('strval', (array) $this->getParameter('app.team_pages'));

        return \in_array($page, $pages, true) ? $this->team->findActiveByCity($city) : [];
    }
}

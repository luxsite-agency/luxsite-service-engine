<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Services;

use App\Entity\ServiceWork;
use App\Repository\ServiceCityRepository;
use App\ServiceSite\EntityPages;
use App\ServiceSite\ServiceCityAware;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/**
 * Сторінка запису (app.entity_pages): кейс ServiceWork і майстер ServiceTeamMember за адресою /<префікс>/<slug>/
 * (ru — /ru/…). Маршрут спрацьовує лише для наявного активного запису зі slug (умова entity_pages), інакше роутер
 * іде далі (каталог, legacy-301, 404). Пріоритет 6: вище за сторінки app.pages (5), бо префікс зарезервований.
 * Шаблон: services/entity/<тип>.html.twig (work, member) із паку, нема — services/entity/show.html.twig.
 * noindex запису — meta robots і X-Robots-Tag «noindex, follow».
 */
final class EntityPageController extends AbstractController
{
    use ServiceCityAware;

    public function __construct(
        private readonly EntityPages $entityPages,
        private readonly Environment $twig,
        private readonly ServiceCityRepository $cities,
    ) {
    }

    #[Route(
        path: ['uk' => '/{prefix}/{slug}/', 'ru' => '/ru/{prefix}/{slug}/'],
        name: 'sv_entity',
        requirements: ['prefix' => '[a-z0-9]+(?:-[a-z0-9]+)*', 'slug' => '[a-z0-9]+(?:-[a-z0-9]+)*'],
        priority: 6,
        condition: "request.attributes.has('service_city') and service('entity_pages').matches(request, params)",
    )]
    public function show(Request $request, string $prefix, string $slug): Response
    {
        $site = $this->serviceSite($request);
        $city = $this->serviceCity($request);
        $locale = $request->getLocale();
        $entity = $this->entityPages->find($city, $prefix, $slug, $locale)
            ?? throw $this->createNotFoundException('Сторінки нема.');
        $this->requireInLocale($entity, $locale);

        $kind = EntityPages::kindOfRecord($entity);
        $view = 'services/entity/' . $kind . '.html.twig';
        if (!$this->twig->getLoader()->exists($view)) {
            $view = 'services/entity/show.html.twig';
        }
        $altUrls = $this->altUrls('sv_entity', static fn (string $l): array => ['prefix' => $prefix, 'slug' => $entity->slug($l)], $entity);
        $response = $this->render($view, [
            'site' => $site,
            'city' => $city,
            'locale' => $locale,
            'entity' => $entity,
            'kind' => $kind,
            'prefix' => $prefix,
            'pageNoindex' => $entity->isNoindex(),
            'altUrls' => $altUrls,
            // кейс без міста однаковий на всіх хостах: canonical — на апекс, як у блозі
            'canonicalUrls' => $entity instanceof ServiceWork && $entity->getCity() === null
                ? $this->apexUrls($altUrls, $city, $this->cities->findActiveApex($site)) : null,
        ]);
        if ($entity->isNoindex()) {
            $response->headers->set('X-Robots-Tag', 'noindex, follow');
        }

        return $response;
    }
}

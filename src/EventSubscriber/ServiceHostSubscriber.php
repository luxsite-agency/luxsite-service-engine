<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\EventSubscriber;

use App\ServiceSite\ApexCityPaths;
use App\ServiceSite\ServiceHostResolver;
use App\ServiceSite\SiteLocales;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * До роутингу (після першої перевірки AdminHostSubscriber, перед RouterListener)
 * резолвить хости сервісних сайтів і кладе тенант у request attributes.
 * Роути сервісного профілю мають `priority: 10` + condition на цей атрибут —
 * на хостах міських сайтів condition хибний і роутинг працює як раніше,
 * жоден існуючий екшен не змінюється.
 */
final class ServiceHostSubscriber implements EventSubscriberInterface
{
    public const ATTR_SITE = 'service_site';
    public const ATTR_CITY = 'service_city';
    public const ATTR_CITY_FOLDER = 'service_city_folder';

    public function __construct(
        private readonly ServiceHostResolver $resolver,
        private readonly SiteLocales $locales,
        private readonly ApexCityPaths $paths,
        #[Autowire(env: 'ADMIN_HOST')]
        private readonly string $adminHost,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onKernelRequest', 35]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $host = strtolower($request->getHost());

        // Адмін-хост обслуговує тільки адмінку — сервісний резолв там не потрібен
        if ($host === strtolower($this->adminHost)) {
            return;
        }

        $resolved = $this->resolver->resolveByHost($host);
        if ($resolved === null) {
            return;
        }

        ['site' => $site, 'city' => $city] = $resolved;
        $path = $request->getPathInfo();
        $uri = $request->getRequestUri();
        $query = str_contains($uri, '?') ? substr($uri, strpos($uri, '?')) : '';
        if ($city->livesOnApex()) {
            if ($path === '/robots.txt') {
                $event->setResponse(new Response("User-agent: *\nAllow: /\n", 200, ['Content-Type' => 'text/plain']));
            } else {
                $event->setResponse(new RedirectResponse($city->publicBaseUrl() . $path . $query, 301));
            }
            return;
        }

        if ($city->isApex()) {
            $folderCity = $this->paths->cityForPath($site, $path);
            $locale = $this->locales->ofPath($path);
            if ($folderCity === null && $locale !== $this->locales->default()) {
                $oldPath = $this->locales->withoutPrefix($path);
                $oldCity = $this->paths->cityForPath($site, $oldPath);
                if ($oldCity !== null) {
                    $folder = $oldCity->apexFolder();
                    $tail = substr($oldPath, strlen($folder));
                    $event->setResponse(new RedirectResponse($request->getBaseUrl() . $folder . '/' . $locale . ($tail ?: '/') . $query, 301));
                    return;
                }
            }

            if ($folderCity !== null) {
                $folder = $folderCity->apexFolder();
                if ($path === $folder && $request->isMethodSafe()) {
                    $event->setResponse(new RedirectResponse($request->getBaseUrl() . $folder . '/' . $query, 301));
                    return;
                }
                $this->mount($request, $folder);
                $city = $folderCity;
                $request->attributes->set(self::ATTR_CITY_FOLDER, $folder);
            }
        }

        $request->attributes->set(self::ATTR_SITE, $site);
        $request->attributes->set(self::ATTR_CITY, $city);
    }

    private function mount(Request $request, string $folder): void
    {
        // Для Symfony тека поводиться як ім'я вхідного скрипта: входить у base URL, але не в base path ассетів.
        $server = $request->server->all();
        $headers = $request->headers->all();
        $uriPath = explode('?', $request->getRequestUri(), 2)[0];
        $script = substr($uriPath, 0, -strlen($request->getPathInfo())) . $folder;
        $request->initialize(
            $request->query->all(),
            $request->request->all(),
            $request->attributes->all(),
            $request->cookies->all(),
            $request->files->all(),
            ['SCRIPT_NAME' => $script, 'SCRIPT_FILENAME' => $script] + $server,
            $request->getContent(),
        );
        try {
            $request->headers->replace($headers);
            $request->getBaseUrl();
            $request->getBasePath();
            $request->getPathInfo();
        } finally {
            $request->server->replace($server);
        }
    }
}

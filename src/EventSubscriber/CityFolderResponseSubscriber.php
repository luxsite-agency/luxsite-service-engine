<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\ServiceCity;
use App\ServiceSite\SiteLocales;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class CityFolderResponseSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly SiteLocales $locales)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => ['onResponse', -11]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $folder = $request->attributes->get(ServiceHostSubscriber::ATTR_CITY_FOLDER);
        $city = $request->attributes->get(ServiceHostSubscriber::ATTR_CITY);
        $response = $event->getResponse();
        $html = $response->getContent();
        if (!$event->isMainRequest() || !\is_string($folder) || !$city instanceof ServiceCity
            || !str_contains((string) $response->headers->get('Content-Type'), 'text/html') || $html === false
        ) {
            return;
        }

        $path = $request->attributes->get('service_city_index_path', $this->locales->withoutPrefix($request->getPathInfo()));
        $robots = match (true) {
            $city->isNoindex() => 'noindex, nofollow',
            !$city->isApexPathIndexable($path) => 'noindex, follow',
            default => null,
        };
        if ($robots !== null && ($city->isNoindex() || !str_contains((string) $response->headers->get('X-Robots-Tag'), 'noindex'))) {
            $response->headers->set('X-Robots-Tag', $robots);
        }

        // Токенізація зберігає оригінальні лапки, розмітку та вміст скриптів і стилів.
        $html = preg_replace_callback(
            '~<!--.*?-->|<(script|style|textarea|title)\b[^>]*>.*?</\1\s*>|<[a-z](?:[^>"\x27]|"[^"]*"|\x27[^\x27]*\x27)*>|</head\s*>~is',
            function (array $match) use ($folder, &$robots): string {
                $tag = $match[0];
                if (isset($match[1]) || str_starts_with($tag, '<!--')) {
                    return $tag;
                }
                if (preg_match('~^</head\s*>$~i', $tag) && $robots !== null) {
                    return '<meta name="robots" content="' . $robots . '">' . $tag;
                }
                if ($robots !== null && preg_match('~^<meta\b[^>]*\sname\s*=\s*(?:"robots"|\x27robots\x27|robots(?=[\s/>]))~is', $tag)) {
                    if (!str_contains(strtolower($tag), 'noindex') || $robots === 'noindex, nofollow') {
                        $tag = '<meta name="robots" content="' . $robots . '">';
                    }
                    $robots = null;
                    return $tag;
                }

                return $this->prefixLinks($tag, $folder);
            },
            $html,
        ) ?? $html;
        if ($html !== $response->getContent()) {
            $response->setContent($html);
            $response->headers->remove('Content-Length');
        }
    }

    private function prefixLinks(string $tag, string $folder): string
    {
        if (stripos($tag, 'href') === false) {
            return $tag;
        }

        return preg_replace_callback(
            '~(\s([^\s=/>]+)\s*=\s*)(?:"[^"]*"|\x27[^\x27]*\x27|[^\s>]+)~',
            function (array $attribute) use ($folder): string {
                if (strtolower($attribute[2]) !== 'href') {
                    return $attribute[0];
                }
                $value = substr($attribute[0], strlen($attribute[1]));
                $url = trim($value, "\"'");
                $path = preg_split('/[?#]/', html_entity_decode($url, ENT_QUOTES | ENT_HTML5), 2)[0];
                $unlocalized = $this->locales->withoutPrefix($path);
                if (!str_starts_with($path, '/') || str_starts_with($path, '//')
                    || $path === $folder || str_starts_with($path, $folder . '/')
                    || $unlocalized === $folder || str_starts_with($unlocalized, $folder . '/')
                    || preg_match('~^/(?:build|media|uploads|images|admin|api/admin)(?:/|$)|\.[a-z0-9]+$~i', $path)
                ) {
                    return $attribute[0];
                }

                $offset = strlen($attribute[1]) + (str_starts_with($value, '"') || str_starts_with($value, "'") ? 1 : 0);
                return substr_replace($attribute[0], $folder, $offset, 0);
            },
            $tag,
        ) ?? $tag;
    }
}

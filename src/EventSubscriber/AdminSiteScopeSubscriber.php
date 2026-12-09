<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Security\AdminSiteScope;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Межа сайтів у CRUD адмінки (/admin): після файрвола (8), до контролера EasyAdmin. API, MCP і студія мають свою
 * перевірку брендів (User::canAccessSite, токени) і сюди не потрапляють.
 */
final class AdminSiteScopeSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly AdminSiteScope $scope)
    {
    }

    public static function getSubscribedEvents(): array
    {
        // зняти межу першим (до хоста й маршрутів міст, 35+): одне ядро може обробити кілька запитів поспіль
        return [KernelEvents::REQUEST => [['onRequestStart', 512], ['onKernelRequest', 6]]];
    }

    public function onRequestStart(RequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->scope->apply(false);
        }
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest() && str_starts_with($event->getRequest()->getPathInfo(), '/admin')) {
            $this->scope->apply();
        }
    }
}

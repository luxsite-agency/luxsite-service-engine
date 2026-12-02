<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Strict-Transport-Security з паку (app.hsts, напр. «max-age=31536000; includeSubDomains»): сайт, чий попередній край слав
 * HSTS, шле його й далі з кожною відповіддю рушія. Порожньо (за замовчуванням) — заголовка нема; наявний не перезаписується.
 */
final class HstsSubscriber implements EventSubscriberInterface
{
    public function __construct(#[Autowire('%app.hsts%')] private readonly string $hsts = '')
    {
        if (preg_match('/^[\x20-\x7e]*$/', $hsts) !== 1) {
            throw new \InvalidArgumentException('app.hsts: лише друковані ASCII-символи одним рядком, напр. «max-age=31536000; includeSubDomains».');
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => ['onResponse', -64]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if ($this->hsts === '' || !$event->isMainRequest() || $event->getResponse()->headers->has('Strict-Transport-Security')) {
            return;
        }
        $event->getResponse()->headers->set('Strict-Transport-Security', $this->hsts);
    }
}

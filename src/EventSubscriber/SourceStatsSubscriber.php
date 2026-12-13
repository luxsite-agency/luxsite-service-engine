<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\ServiceSite;
use App\ServiceSite\Sources\SourceOf;
use App\ServiceSite\Sources\SourceStats;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Облік джерел (app.source_stats): після відповіді (kernel.terminate) — +1 переходу для GET-сторінки сайту з кодом 200
 * і text/html, якщо джерело відоме (SourceOf). Як у воркера, з якого сайт переїхав: статика, 404, POST, прямі заходи
 * й внутрішні переходи не рахуються. Збій запису на відповідь не впливає.
 */
final class SourceStatsSubscriber
{
    public function __construct(
        private readonly SourceStats $stats,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[AsEventListener(KernelEvents::TERMINATE)]
    public function onTerminate(TerminateEvent $event): void
    {
        if (!$this->stats->isEnabled()) {
            return;
        }
        $request = $event->getRequest();
        $response = $event->getResponse();
        $site = $request->attributes->get(ServiceHostSubscriber::ATTR_SITE);
        if (!$site instanceof ServiceSite || $site->getId() === null || !$request->isMethod('GET') || $response->getStatusCode() !== 200
            || !str_contains((string) $response->headers->get('Content-Type', ''), 'text/html')) {
            return;
        }
        $source = SourceOf::classify(
            (string) $request->headers->get('user-agent', ''),
            (string) $request->headers->get('referer', ''),
            \is_scalar($utm = $request->query->all()['utm_source'] ?? '') ? (string) $utm : '',
            $request->getHost(),
        );
        if ($source === null) {
            return;
        }
        try {
            $this->stats->record((int) $site->getId(), $source['kind'], $source['source'], $request->attributes->get(ServiceHostSubscriber::ATTR_CITY_FOLDER, '') . $request->getPathInfo());
        } catch (\Throwable $e) {
            $this->logger->warning('source stats: {error}', ['error' => $e->getMessage()]);
        }
    }
}

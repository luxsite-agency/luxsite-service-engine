<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Security;

use App\Doctrine\SiteScopeFilter;
use App\Entity\ServiceSite;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Які сайти бачить користувач в адмінці (07.12.2026, запит satelits: модератор працює лише зі своїми сайтами).
 * Адмін — усі. Інший користувач з полем «Сайти» (User::$sites, slug-и) — лише їх; поле порожнє — усі, як було до цього.
 * Межу тримає Doctrine-фільтр SiteScopeFilter: вмикає його apply() на початку запиту адмінки.
 */
final class AdminSiteScope
{
    /** @var list<int>|null null — без обмеження */
    private ?array $ids = null;

    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * Увімкнути межу для поточного користувача на запиті адмінки ($adminRequest) або зняти на будь-якому іншому
     * (одне ядро може обробити кілька запитів поспіль). Повертає, чи межа діє.
     */
    public function apply(bool $adminRequest = true): bool
    {
        $this->ids = null;
        $filters = $this->em->getFilters();
        if ($filters->isEnabled(SiteScopeFilter::NAME)) {
            $filters->disable(SiteScopeFilter::NAME); // межа попереднього запиту того ж ядра; slug-и → id без межі
        }
        if (!$adminRequest) {
            return false;
        }
        $user = $this->security->getUser();
        if (!$user instanceof User || $user->getSites() === null || $this->security->isGranted('ROLE_ADMIN')) {
            return false;
        }
        $ids = [];
        foreach ($this->em->getRepository(ServiceSite::class)->findBy(['slug' => $user->getSites()]) as $site) {
            $ids[] = (int) $site->getId();
        }
        $this->ids = $ids;
        $filters->enable(SiteScopeFilter::NAME)->setParameter('sites', implode(',', $ids) ?: '0');

        return true;
    }

    public function isLimited(): bool
    {
        return $this->ids !== null;
    }
}

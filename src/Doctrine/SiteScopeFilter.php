<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Doctrine;

use App\Entity\ServiceSite;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Filter\SQLFilter;

/**
 * Межа сайтів для користувача адмінки (App\Security\AdminSiteScope; 07.12.2026): списки, картки, випадні списки
 * зв'язків і пошук за id бачать лише записи дозволених сайтів. Запис належить сайту напряму (site_id), через місто
 * (city_id), послугу (item_id) чи сторінку (page_id); таблиці без цих зв'язків (користувачі, токени) не обмежуються.
 * Параметр sites — id сайтів через кому, лише цілі числа (ставить підписник, не користувач).
 */
final class SiteScopeFilter extends SQLFilter
{
    public const NAME = 'site_scope';

    /** Зв'язок → таблиця, через яку запис належить сайту */
    private const VIA = ['city' => 'service_city', 'item' => 'service_item', 'page' => 'service_page'];

    public function addFilterConstraint(ClassMetadata $targetEntity, string $targetTableAlias): string
    {
        $ids = $this->ids();
        if ($targetEntity->getName() === ServiceSite::class) {
            return sprintf('%s.id IN (%s)', $targetTableAlias, $ids);
        }
        if ($this->belongsToSite($targetEntity, 'site')) {
            return sprintf('%s.%s IN (%s)', $targetTableAlias, $targetEntity->getSingleAssociationJoinColumnName('site'), $ids);
        }
        $or = [];
        foreach (self::VIA as $field => $table) {
            if ($targetEntity->hasAssociation($field) && $targetEntity->isSingleValuedAssociation($field)) {
                $or[] = sprintf('%s.%s IN (SELECT ss.id FROM %s ss WHERE ss.site_id IN (%s))', $targetTableAlias, $targetEntity->getSingleAssociationJoinColumnName($field), $table, $ids);
            }
        }

        return $or === [] ? '' : '(' . implode(' OR ', $or) . ')';
    }

    private function belongsToSite(ClassMetadata $meta, string $field): bool
    {
        return $meta->hasAssociation($field) && $meta->isSingleValuedAssociation($field)
            && $meta->getAssociationTargetClass($field) === ServiceSite::class;
    }

    /** Список id для IN (…); порожній — 0, щоб не показати нічого */
    private function ids(): string
    {
        $raw = $this->hasParameter('sites') ? trim($this->getParameter('sites'), "'") : '';
        $ids = array_filter(array_map('intval', explode(',', $raw)), static fn (int $id): bool => $id > 0);

        return $ids === [] ? '0' : implode(',', $ids);
    }
}

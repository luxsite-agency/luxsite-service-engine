<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

use App\Entity\ServiceCity;
use App\Entity\ServiceTeamMember;
use App\Entity\ServiceWork;
use App\Repository\ServiceTeamMemberRepository;
use App\Repository\ServiceWorkRepository;
use Symfony\Bundle\FrameworkBundle\Routing\Attribute\AsRoutingConditionService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Публічні сторінки записів (app.entity_pages): тип => префікс адреси. Типи: work (ServiceWork, кейси) і member
 * (ServiceTeamMember, команда). Адреса /<префікс>/<slug>/ (ru — /ru/…); запис без slug_uk сторінки не має.
 * Умова маршруту sv_entity: service('entity_pages').matches(request, params) — як root_slugs для сторінок.
 */
#[AsRoutingConditionService(alias: 'entity_pages')]
final class EntityPages implements ResetInterface
{
    public const KINDS = ['work', 'member'];

    /** @var array<string, object|null> */
    private array $memo = [];

    /** @param array<string, string> $pages тип => префікс */
    public function __construct(
        private readonly ServiceWorkRepository $works,
        private readonly ServiceTeamMemberRepository $members,
        #[Autowire('%app.entity_pages%')]
        private readonly array $pages = [],
    ) {
    }

    /**
     * Налаштовані типи й префікси: невідомий тип чи префікс не з [a-z0-9-] ігноруються (bin/site validate їх відхиляє).
     *
     * @return array<string, string>
     */
    public function prefixes(): array
    {
        $out = [];
        foreach ($this->pages as $kind => $prefix) {
            if (\in_array($kind, self::KINDS, true) && \is_string($prefix) && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $prefix) === 1) {
                $out[$kind] = $prefix;
            }
        }

        return $out;
    }

    public function enabled(): bool
    {
        return $this->prefixes() !== [];
    }

    public function prefixOf(string $kind): ?string
    {
        return $this->prefixes()[$kind] ?? null;
    }

    public function kindOf(string $prefix): ?string
    {
        $kind = array_search($prefix, $this->prefixes(), true);

        return $kind === false ? null : $kind;
    }

    /** @param array<string, mixed> $params */
    public function matches(Request $request, array $params): bool
    {
        $city = $request->attributes->get('service_city');
        if (!$city instanceof ServiceCity) {
            return false;
        }

        return $this->find($city, (string) ($params['prefix'] ?? ''), (string) ($params['slug'] ?? ''), (string) ($params['_locale'] ?? 'uk')) !== null;
    }

    public function find(ServiceCity $city, string $prefix, string $slug, string $locale): ServiceWork|ServiceTeamMember|null
    {
        $kind = $this->kindOf($prefix);
        if ($kind === null || $slug === '') {
            return null;
        }
        $key = $kind . '|' . $city->getId() . '|' . $locale . '|' . $slug;
        if (!\array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $kind === 'work'
                ? $this->works->findOneLiveBySlug($city, $slug, $locale)
                : $this->members->findOneLiveBySlug($city, $slug, $locale);
        }
        $found = $this->memo[$key];

        return $found instanceof ServiceWork || $found instanceof ServiceTeamMember ? $found : null;
    }

    /**
     * Живі записи зі сторінкою для sitemap міста: [тип, префікс, запис].
     *
     * @return list<array{0: string, 1: string, 2: ServiceWork|ServiceTeamMember}>
     */
    public function liveRecords(ServiceCity $city): array
    {
        $out = [];
        foreach ($this->prefixes() as $kind => $prefix) {
            $records = $kind === 'work' ? $this->works->findLivePages($city) : $this->members->findLivePages($city);
            foreach ($records as $record) {
                $out[] = [$kind, $prefix, $record];
            }
        }

        return $out;
    }

    public static function kindOfRecord(object $record): string
    {
        return $record instanceof ServiceTeamMember ? 'member' : 'work';
    }

    public function reset(): void
    {
        $this->memo = [];
    }
}

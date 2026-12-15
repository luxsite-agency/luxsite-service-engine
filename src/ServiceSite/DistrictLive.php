<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

use App\Entity\ServiceDistrict;
use App\Entity\ServiceRelation;
use App\ServiceSite\Redirect\RedirectPath;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class DistrictLive
{
    private readonly ?array $relation;
    private readonly int $min;
    private readonly ?string $redirect;

    /** @var \WeakMap<Request, array<int, array<int, array<string, int>>>> */
    private \WeakMap $counts;

    public function __construct(
        private readonly EntityManagerInterface $em,
        Relations $relations,
        private readonly SiteLocales $locales,
        private readonly RequestStack $requests,
        #[Autowire('%app.district_live%')]
        ?array $config = null,
    ) {
        $this->counts = new \WeakMap();
        $key = $config['relation'] ?? null;
        $this->relation = \is_string($key) ? $relations->resolve($key) : null;
        if ($config !== null && $this->relation === null) {
            throw new \InvalidArgumentException(sprintf(
                'app.district_live.relation: невідомий ключ «%s». Доступні ключі app.relations: %s.',
                \is_string($key) ? $key : '',
                implode(', ', $relations->keys()) ?: 'немає',
            ));
        }
        if ($this->relation !== null && $this->relation['def'][$this->relation['reverse'] ? 'to' : 'from'] !== 'district') {
            throw new \InvalidArgumentException('app.district_live.relation: ключ має читатися з боку району.');
        }

        $min = $config['min'] ?? 1;
        if (!\is_int($min) || $min < 1) {
            throw new \InvalidArgumentException('app.district_live.min: очікується ціле число від 1.');
        }
        $this->min = $min;

        $redirect = $config['redirect'] ?? null;
        $target = \is_string($redirect) && str_starts_with($redirect, '/') ? RedirectPath::normalizeTarget($redirect) : null;
        if ($redirect !== null && ($target === null || str_contains($target, '\\'))) {
            throw new \InvalidArgumentException('app.district_live.redirect: очікується шлях на цьому сайті або null.');
        }
        $this->redirect = $target;
    }

    public function enabled(): bool
    {
        return $this->relation !== null;
    }

    public function isLive(ServiceDistrict $district, string $locale): bool
    {
        if (!$this->enabled()) {
            return true;
        }

        $city = $district->getCity();
        $cityId = $city->getId();
        if ($district->getId() === null || $cityId === null) {
            return false;
        }

        $request = $this->requests->getMainRequest();
        if ($request === null) {
            $counts = $this->countInCity($cityId);
        } else {
            $byCity = $this->counts[$request] ?? [];
            $counts = $byCity[$cityId] ??= $this->countInCity($cityId);
            $this->counts[$request] = $byCity;
        }

        return ($counts[$district->getId()][$locale] ?? 0) >= $this->min;
    }

    public function redirectPath(string $locale): ?string
    {
        return $this->redirect === null ? null : RedirectPath::encode($this->locales->localizePath($this->redirect, $locale));
    }

    /** @return array<int, array<string, int>> */
    private function countInCity(int $cityId): array
    {
        $def = $this->relation['def'];
        $districtSide = $this->relation['reverse'] ? 'to' : 'from';
        $recordSide = $this->relation['reverse'] ? 'from' : 'to';
        $type = $def[$recordSide];
        $class = Relations::TYPES[$type];
        $metadata = $this->em->getClassMetadata($class);
        $query = $this->em->createQueryBuilder()
            ->select('d.id AS districtId')
            ->from(ServiceDistrict::class, 'd')
            ->innerJoin(ServiceRelation::class, 'r', 'ON', "r.{$districtSide}Id = d.id")
            ->innerJoin($class, 'record', 'ON', "record.id = r.{$recordSide}Id")
            ->where('IDENTITY(d.city) = :city')
            ->andWhere("r.{$districtSide}Type = :districtType AND r.{$recordSide}Type = :recordType")
            ->andWhere('r.key = :key AND record.active = true')
            ->setParameter('city', $cityId)
            ->setParameter('districtType', 'district')
            ->setParameter('recordType', $type)
            ->setParameter('key', $def['key']);

        // Беремо лише поля, за якими related() визначає наявність запису мовою сторінки.
        $translatedFields = [];
        foreach ($this->locales->deployment() as $locale) {
            if (!$this->locales->needsOwnContent($locale) && !($type === 'district' && \in_array($locale, SiteLocales::OWN_CONTENT, true))) {
                continue;
            }

            $translatedFields[$locale] = [];
            foreach ($type === 'district' ? ['name'] : ['title', 'name'] as $property) {
                $field = $property . ucfirst($locale);
                if ($metadata->hasField($field)) {
                    $query->addSelect("record.$field AS $field");
                    $translatedFields[$locale][] = $field;
                }
            }
        }

        $counts = [];
        foreach ($query->getQuery()->getScalarResult() as $row) {
            $id = (int) $row['districtId'];
            foreach ($this->locales->deployment() as $locale) {
                $fields = $translatedFields[$locale] ?? null;
                if ($fields === null || array_any($fields, static fn (string $field): bool => trim((string) $row[$field]) !== '')) {
                    $counts[$id][$locale] = ($counts[$id][$locale] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }
}

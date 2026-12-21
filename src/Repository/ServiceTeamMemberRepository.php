<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ServiceCity;
use App\Entity\ServiceTeamMember;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ServiceTeamMember>
 */
class ServiceTeamMemberRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ServiceTeamMember::class);
    }

    /** Активний майстер міста за слагом у мові: порожній slugRu/En/Es = uk-слаг */
    public function findOneLiveBySlug(ServiceCity $city, string $slug, string $locale): ?ServiceTeamMember
    {
        $condition = match ($locale) {
            'en' => '(m.slugEn = :slug OR (m.slugEn IS NULL AND m.slugUk = :slug))',
            'es' => '(m.slugEs = :slug OR (m.slugEs IS NULL AND m.slugUk = :slug))',
            'ru' => '(m.slugRu = :slug OR (m.slugRu IS NULL AND m.slugUk = :slug))',
            default => 'm.slugUk = :slug',
        };

        return $this->createQueryBuilder('m')
            ->where('m.active = true')->andWhere('m.city = :city')->setParameter('city', $city)
            ->andWhere($condition)->setParameter('slug', $slug)
            ->orderBy('m.id', 'ASC')->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();
    }

    /**
     * Майстри зі сторінкою (є slug) для sitemap міста.
     *
     * @return list<ServiceTeamMember>
     */
    public function findLivePages(ServiceCity $city): array
    {
        return $this->createQueryBuilder('m')
            ->where('m.active = true')->andWhere('m.slugUk IS NOT NULL')->andWhere('m.city = :city')->setParameter('city', $city)
            ->orderBy('m.position', 'ASC')->addOrderBy('m.id', 'ASC')
            ->getQuery()->getResult();
    }

    /** @return ServiceTeamMember[] */
    public function findActiveByCity(ServiceCity $city): array
    {
        return $this->findBy(['city' => $city, 'active' => true], ['position' => 'ASC', 'id' => 'ASC']);
    }
}

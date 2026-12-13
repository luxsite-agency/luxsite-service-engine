<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ServicePost;
use App\Entity\ServiceSite;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ServicePost>
 *
 * «Зараз» передаємо з PHP (:now), а не CURRENT_TIMESTAMP(): Doctrine пише дати в таймзоні PHP
 * (Europe/Kyiv), а MySQL рахує CURRENT_TIMESTAMP у своїй (UTC у контейнері) — свіжий пост
 * «з майбутнього» три години віддавав 404 (спіймано приймачем content-studio 2026-09-09).
 */
class ServicePostRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ServicePost::class);
    }

    /**
     * Предикат «стаття існує мовою» (дзеркало ServicePost::existsIn): uk і ru — є uk-слаг (ru падає на нього, як і раніше),
     * en (es) — є і slugEn, і titleEn (slugEs, titleEs). null — без умови за мовою (як до 22.10.2026).
     */
    public static function localeCondition(?string $locale, string $alias = 'p'): ?string
    {
        return match ($locale) {
            null => null,
            'en' => "($alias.slugEn IS NOT NULL AND $alias.slugEn <> '' AND $alias.titleEn IS NOT NULL AND $alias.titleEn <> '')",
            'es' => "($alias.slugEs IS NOT NULL AND $alias.slugEs <> '' AND $alias.titleEs IS NOT NULL AND $alias.titleEs <> '')",
            default => "($alias.slugUk IS NOT NULL AND $alias.slugUk <> '')",
        };
    }

    /**
     * @param array{key: string, default: bool, others: list<string>}|null $section розділ статей (PostSections::filter), null — усі
     *
     * @return ServicePost[]
     */
    public function findPublishedBySite(ServiceSite $site, int $limit = 50, ?string $locale = null, ?array $section = null): array
    {
        return $this->published($site, $locale, $section)
            ->orderBy('p.publishedAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()->getResult();
    }

    /**
     * Сторінка списку блогу (/blog/page/N/): $perPage статей зі зсувом; $perPage <= 0 = усі.
     *
     * @param array{key: string, default: bool, others: list<string>}|null $section
     *
     * @return ServicePost[]
     */
    public function findPublishedBySitePage(ServiceSite $site, int $page, int $perPage, ?string $locale = null, ?array $section = null): array
    {
        $qb = $this->published($site, $locale, $section)
            ->orderBy('p.publishedAt', 'DESC')
            ->addOrderBy('p.id', 'DESC');
        if ($perPage > 0) {
            $qb->setFirstResult(max(0, $page - 1) * $perPage)->setMaxResults($perPage);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Чи є хоч одна опублікована стаття (меню й sitemap ховають порожній блог).
     *
     * @param array{key: string, default: bool, others: list<string>}|null $section
     */
    public function countPublishedBySite(ServiceSite $site, ?string $locale = null, ?array $section = null): int
    {
        return (int) $this->published($site, $locale, $section)
            ->select('COUNT(p.id)')
            ->getQuery()->getSingleScalarResult();
    }

    /**
     * Опубліковані статті сайту (+ умова мови й розділу, якщо задано). Типовий розділ — статті без розділу й з розділом,
     * якого вже нема в паку (others — решта ключів app.post_sections).
     *
     * @param array{key: string, default: bool, others: list<string>}|null $section
     */
    private function published(ServiceSite $site, ?string $locale, ?array $section = null): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->createQueryBuilder('p')
            ->where('p.site = :site')->setParameter('site', $site)
            ->andWhere('p.active = true')
            ->andWhere('p.publishedAt IS NOT NULL AND p.publishedAt <= :now')->setParameter('now', new \DateTimeImmutable());
        $cond = self::localeCondition($locale);
        if ($cond !== null) {
            $qb->andWhere($cond);
        }
        if ($section !== null && $section['default']) {
            // єдиний розділ — усі статті сайту
            if ($section['others'] !== []) {
                $qb->andWhere('p.section IS NULL OR p.section NOT IN (:sectionOthers)')->setParameter('sectionOthers', $section['others']);
            }
        } elseif ($section !== null) {
            $qb->andWhere('p.section = :section')->setParameter('section', $section['key']);
        }

        return $qb;
    }

    /**
     * Пошук по слагу колонки поточної локалі.
     * Для ru порожній slugRu = «використовується uk-слаг» (див. ServiceCategoryRepository).
     */
    public function findOnePublishedBySlug(ServiceSite $site, string $slug, string $locale): ?ServicePost
    {
        $condition = match ($locale) {
            'ru' => '(p.slugRu = :slug OR (p.slugRu IS NULL AND p.slugUk = :slug))',
            'en' => "(p.slugEn = :slug AND p.titleEn IS NOT NULL AND p.titleEn <> '')",
            'es' => "(p.slugEs = :slug AND p.titleEs IS NOT NULL AND p.titleEs <> '')",
            default => 'p.slugUk = :slug',
        };

        return $this->createQueryBuilder('p')
            ->where('p.site = :site')->setParameter('site', $site)
            ->andWhere($condition)->setParameter('slug', $slug)
            ->andWhere('p.active = true')
            ->andWhere('p.publishedAt IS NOT NULL AND p.publishedAt <= :now')->setParameter('now', new \DateTimeImmutable())
            ->orderBy('p.slugRu', 'DESC')
            ->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();
    }

    public function findOneBySiteAndLegacyId(ServiceSite $site, int $legacyId): ?ServicePost
    {
        return $this->findOneBy(['site' => $site, 'legacyId' => $legacyId]);
    }
}

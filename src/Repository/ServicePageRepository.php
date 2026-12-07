<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ServiceCity;
use App\Entity\ServicePage;
use App\Entity\ServiceSite;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ServicePage>
 */
class ServicePageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ServicePage::class);
    }

    /** Найбільше дочірніх у списку на сторінці батька: довідник на тисячі сторінок показує їх пошуком чи текстом, не картками */
    public const CHILDREN_LIMIT = 500;

    /**
     * Активна сторінка за шляхом адреси без слешів по краях («vakansii», «vakansii/likar», «vakansii/kyiv/likar») у мові
     * $locale: останній сегмент — слаг сторінки, попередні — слаги батька й діда; усі активні. Для ru порожній slugRu =
     * «використовується uk-слаг» (як у послуг). Місто тут не перевіряється — це робить контролер (404).
     * Порівняння в БД без регістру (колація), тому шлях звіряється ще раз — з регістром.
     */
    public function findOneActiveByPath(ServiceSite $site, string $path, string $locale): ?ServicePage
    {
        $segments = explode('/', trim($path, '/'));
        if (\count($segments) > ServicePage::MAX_DEPTH || \in_array('', $segments, true)) {
            return null;
        }
        $ids = $this->activeIdsBySlug($site, (string) end($segments), $locale);
        if ($ids === []) {
            return null;
        }
        $qb = $this->createQueryBuilder('p')
            ->where('p.id IN (:ids)')->setParameter('ids', $ids);
        $alias = 'p';
        foreach (array_reverse($segments) as $i => $slug) {
            if ($i > 0) {
                $qb->innerJoin($alias . '.parent', 'p' . $i)->addSelect('p' . $i);
                $alias = 'p' . $i;
            }
            if ($i > 0) {
                $qb->andWhere(self::slugCondition($alias, $locale, 'slug' . $i))->setParameter('slug' . $i, $slug);
            }
        }
        $qb->andWhere($alias . '.parent IS NULL');
        /** @var list<ServicePage> $candidates */
        $candidates = $qb->getQuery()->getResult();
        foreach ($candidates as $page) {
            if ($page->hasOwnPage() && $page->isLive() && $page->path($locale) === implode('/', $segments)) {
                return $page;
            }
        }

        return null;
    }

    /**
     * Дочірні сторінки для списку на сторінці батька: активні й видимі в місті, перші CHILDREN_LIMIT, без текстів (partial()).
     *
     * @return list<ServicePage>
     */
    public function findLiveChildren(ServicePage $parent, ServiceCity $city): array
    {
        $qb = $this->createQueryBuilder('p')
            ->select($this->partial('p'))
            ->where('p.parent = :parent')->setParameter('parent', $parent)
            ->andWhere('p.active = true')
            ->andWhere("p.template <> 'folder'")
            ->andWhere(':city NOT MEMBER OF p.hiddenCities')->setParameter('city', $city)
            ->orderBy('p.position', 'ASC')
            ->addOrderBy('p.id', 'ASC')
            ->setMaxResults(self::CHILDREN_LIMIT);

        return $qb->getQuery()->getResult();
    }

    /**
     * Усі сторінки сайту, видимі в місті (карти сайту): активні, предки активні й теж видимі в місті. Без текстів
     * (partial()): на сайті з десятками тисяч сторінок тексти не вмістилися б у пам'ять.
     *
     * @return list<ServicePage>
     */
    public function findLiveBySite(ServiceSite $site, ServiceCity $city): array
    {
        return $this->liveQuery($site, $city)->getQuery()->getResult();
    }

    /**
     * Сторінки з посиланням у футері — ті самі правила, що findLiveBySite.
     *
     * @return list<ServicePage>
     */
    public function findLiveInFooter(ServiceSite $site, ServiceCity $city): array
    {
        return $this->liveQuery($site, $city)->andWhere("p.inFooter = true AND p.template <> 'folder'")->getQuery()->getResult();
    }

    /** Рівнів під сторінкою: 0 — дочірніх нема, 1 — є дочірні, 2 — є й онуки */
    public function subtreeHeight(ServicePage $page): int
    {
        $height = 0;
        $condition = 'c.parent = :page';
        while ($height < ServicePage::MAX_DEPTH) {
            $found = $this->createQueryBuilder('c')->select('c.id')->leftJoin('c.parent', 'b')->leftJoin('b.parent', 'a')
                ->where($condition)->setParameter('page', $page)->setMaxResults(1)->getQuery()->getScalarResult();
            if ($found === []) {
                break;
            }
            ++$height;
            $condition = $height === 1 ? 'b.parent = :page' : 'a.parent = :page';
        }

        return $height;
    }

    /**
     * Нащадки сторінки (дочірні й онуки): id → слаги від сторінки вниз, рядками БД без об'єктів.
     *
     * @return array<int, list<array{uk: string, ru: ?string, en: ?string, es: ?string}>>
     */
    public function descendantSlugs(ServicePage $page): array
    {
        $out = [];
        $rows = $this->createQueryBuilder('c')
            ->select('c.id, c.slugUk, c.slugRu, c.slugEn, c.slugEs, b.id AS parentId, b.slugUk AS parentUk, b.slugRu AS parentRu, b.slugEn AS parentEn, b.slugEs AS parentEs')
            ->innerJoin('c.parent', 'b')
            ->where('c.parent = :page OR b.parent = :page')->setParameter('page', $page)
            ->orderBy('c.id', 'ASC')
            ->getQuery()->getArrayResult();
        foreach ($rows as $r) {
            $own = ['uk' => (string) $r['slugUk'], 'ru' => $r['slugRu'], 'en' => $r['slugEn'], 'es' => $r['slugEs']];
            $out[(int) $r['id']] = (int) $r['parentId'] === $page->getId()
                ? [$own] : [['uk' => (string) $r['parentUk'], 'ru' => $r['parentRu'], 'en' => $r['parentEn'], 'es' => $r['parentEs']], $own];
        }

        return $out;
    }

    /**
     * Усі сторінки сайту за шляхом uk-слагів (ключ seed): шлях → id.
     *
     * @return array<string, int>
     */
    public function idsByUkPath(ServiceSite $site): array
    {
        $rows = $this->createQueryBuilder('p')->select('p.id, p.slugUk, IDENTITY(p.parent) AS parentId')
            ->where('p.site = :site')->setParameter('site', $site)->orderBy('p.id', 'ASC')->getQuery()->getArrayResult();
        $byId = array_column($rows, null, 'id');
        $out = [];
        foreach ($rows as $r) {
            $path = (string) $r['slugUk'];
            for ($i = 1, $up = $r['parentId']; $up !== null && isset($byId[$up]) && $i < ServicePage::MAX_DEPTH; ++$i, $up = $byId[$up]['parentId']) {
                $path = $byId[$up]['slugUk'] . '/' . $path;
            }
            $out[$path] = (int) $r['id'];
        }

        return $out;
    }

    private function liveQuery(ServiceSite $site, ServiceCity $city): QueryBuilder
    {
        $qb = $this->createQueryBuilder('p')
            ->select($this->partial('p'), $this->partial('p1'), $this->partial('p2'))
            ->leftJoin('p.parent', 'p1')
            ->leftJoin('p1.parent', 'p2')
            ->where('p.site = :site')->setParameter('site', $site)
            ->setParameter('city', $city)
            ->orderBy('p.position', 'ASC')
            ->addOrderBy('p.id', 'ASC');
        foreach (['p', 'p1', 'p2'] as $a) {
            $qb->andWhere($a === 'p' ? 'p.active = true' : "($a.id IS NULL OR $a.active = true)")
                ->andWhere(":city NOT MEMBER OF $a.hiddenCities");
        }

        return $qb;
    }

    /** Частковий об'єкт: усі поля, крім великих текстів (desc, meta description). Лише для читання списків. */
    private function partial(string $alias): string
    {
        $fields = array_filter($this->getClassMetadata()->getFieldNames(), static fn (string $f): bool => !str_starts_with($f, 'desc') && !str_starts_with($f, 'metaDesc'));

        return sprintf('partial %s.{%s}', $alias, implode(', ', $fields));
    }

    /**
     * Активні сторінки сайту зі слагом мовою $locale (свій слаг або, якщо його нема, uk). Двома запитами, а не одним з OR:
     * OR за різними колонками MySQL перебирав усі сторінки сайту, кожен із двох запитів — один пошук в індексі.
     *
     * @return list<int>
     */
    private function activeIdsBySlug(ServiceSite $site, string $slug, string $locale): array
    {
        $own = ['en' => 'slugEn', 'es' => 'slugEs', 'ru' => 'slugRu'][$locale] ?? null;
        $ids = [];
        foreach ($own === null ? ['p.slugUk = :slug'] : ["p.$own = :slug", "p.slugUk = :slug AND p.$own IS NULL"] as $condition) {
            $rows = $this->createQueryBuilder('p')->select('p.id')
                ->where('p.site = :site')->setParameter('site', $site)
                ->andWhere($condition)->setParameter('slug', $slug)
                ->andWhere('p.active = true')
                ->getQuery()->getSingleColumnResult();
            array_push($ids, ...array_map(intval(...), $rows));
        }

        return $ids;
    }

    private static function slugCondition(string $alias, string $locale, string $param): string
    {
        return match ($locale) {
            'en' => "($alias.slugEn = :$param OR ($alias.slugEn IS NULL AND $alias.slugUk = :$param))",
            'es' => "($alias.slugEs = :$param OR ($alias.slugEs IS NULL AND $alias.slugUk = :$param))",
            'ru' => "($alias.slugRu = :$param OR ($alias.slugRu IS NULL AND $alias.slugUk = :$param))",
            default => "$alias.slugUk = :$param",
        };
    }
}

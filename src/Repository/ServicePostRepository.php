<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ServiceAuthor;
use App\Entity\ServicePost;
use App\Entity\ServicePostCategory;
use App\Entity\ServicePostTag;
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
     * Предикат «стаття існує мовою» (дзеркало ServicePost::existsIn): uk — є uk-слаг; en — є і slugEn, і titleEn;
     * ru — є titleRu і слаг (slugRu, порожній = uk-слаг). Коли ru — головна мова бренду ($mainRussian), російські тексти
     * можуть лежати в uk-полях, тож titleRu не обов'язковий. null — без умови за мовою (як до 22.10.2026).
     */
    public static function localeCondition(?string $locale, string $alias = 'p', bool $mainRussian = false): ?string
    {
        $anyRuSlug = "(($alias.slugRu IS NOT NULL AND $alias.slugRu <> '') OR ($alias.slugUk IS NOT NULL AND $alias.slugUk <> ''))";

        return match ($locale) {
            null => null,
            'ru' => $mainRussian ? $anyRuSlug : "($alias.titleRu IS NOT NULL AND $alias.titleRu <> '' AND $anyRuSlug)",
            'en' => "($alias.slugEn IS NOT NULL AND $alias.slugEn <> '' AND $alias.titleEn IS NOT NULL AND $alias.titleEn <> '')",
            default => "($alias.slugUk IS NOT NULL AND $alias.slugUk <> '')",
        };
    }

    /** @return ServicePost[] */
    public function findPublishedBySite(ServiceSite $site, int $limit = 50, ?string $locale = null): array
    {
        return $this->published($site, $locale)
            ->orderBy('p.publishedAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()->getResult();
    }

    /**
     * Сторінка списку блогу (/blog/page/N/): $perPage статей зі зсувом; $perPage <= 0 = усі.
     *
     * @return ServicePost[]
     */
    public function findPublishedBySitePage(ServiceSite $site, int $page, int $perPage, ?string $locale = null): array
    {
        $qb = $this->published($site, $locale)
            ->orderBy('p.publishedAt', 'DESC')
            ->addOrderBy('p.id', 'DESC');
        if ($perPage > 0) {
            $qb->setFirstResult(max(0, $page - 1) * $perPage)->setMaxResults($perPage);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * «Related guides» під статтею: до $limit інших опублікованих статей сайту мовою $locale, спершу з тієї
     * ж рубрики, решта місць добирається найсвіжішими з інших рубрик.
     *
     * @return ServicePost[]
     */
    public function findRelated(ServiceSite $site, ServicePost $post, string $locale, int $limit = 3): array
    {
        $base = fn () => $this->published($site, $locale)
            ->andWhere('p.id != :self')->setParameter('self', $post->getId())
            ->orderBy('p.publishedAt', 'DESC')
            ->addOrderBy('p.id', 'DESC');

        $same = [];
        if (null !== $post->getCategory()) {
            $same = $base()->andWhere('p.category = :cat')->setParameter('cat', $post->getCategory())
                ->setMaxResults($limit)->getQuery()->getResult();
        }
        if (\count($same) >= $limit) {
            return $same;
        }

        $qb = $base()->setMaxResults($limit - \count($same));
        if ([] !== $same) {
            $qb->andWhere('p.id NOT IN (:taken)')
                ->setParameter('taken', array_map(static fn (ServicePost $p): ?int => $p->getId(), $same));
        }

        return [...$same, ...$qb->getQuery()->getResult()];
    }

    /** Чи є хоч одна опублікована стаття (меню й sitemap ховають порожній блог). */
    public function countPublishedBySite(ServiceSite $site, ?string $locale = null): int
    {
        return (int) $this->published($site, $locale)
            ->select('COUNT(p.id)')
            ->getQuery()->getSingleScalarResult();
    }

    /**
     * Сторінка статей рубрики, автора чи тегу (контентний сайт): мовою $locale, свіжі першими; $perPage <= 0 = усі.
     *
     * @return ServicePost[]
     */
    public function findPublishedFiltered(ServiceSite $site, string $locale, ?ServicePostCategory $category, ?ServiceAuthor $author, int $page, int $perPage, ?ServicePostTag $tag = null): array
    {
        $qb = $this->filtered($site, $locale, $category, $author, $tag)
            ->orderBy('p.publishedAt', 'DESC')
            ->addOrderBy('p.id', 'DESC');
        if ($perPage > 0) {
            $qb->setFirstResult(max(0, $page - 1) * $perPage)->setMaxResults($perPage);
        }

        return $qb->getQuery()->getResult();
    }

    public function countPublishedFiltered(ServiceSite $site, string $locale, ?ServicePostCategory $category, ?ServiceAuthor $author, ?ServicePostTag $tag = null): int
    {
        return (int) $this->filtered($site, $locale, $category, $author, $tag)->select('COUNT(p.id)')->getQuery()->getSingleScalarResult();
    }

    /** Найдовший запит пошуку (символів) і найбільше слів у ньому: решта відкидається */
    public const SEARCH_MAX_LENGTH = 100;
    public const SEARCH_MAX_WORDS = 6;

    /**
     * Слова пошукового запиту: обрізати, стиснути пробіли, до SEARCH_MAX_WORDS слів. Запит коротший за 2 символи — [].
     *
     * @return list<string>
     */
    public static function searchWords(string $query): array
    {
        $query = trim((string) preg_replace('/\s+/u', ' ', mb_substr($query, 0, self::SEARCH_MAX_LENGTH)));
        if (mb_strlen($query) < 2) {
            return [];
        }

        return \array_slice(explode(' ', $query), 0, self::SEARCH_MAX_WORDS);
    }

    /**
     * Опубліковані статті бренду мовою $locale, у заголовку, вступі чи тексті яких є ВСІ слова запиту (без урахування
     * регістру), свіжі першими; $perPage <= 0 = усі. Порожній запит — [].
     *
     * @return ServicePost[]
     */
    public function findSearch(ServiceSite $site, string $locale, string $query, int $page, int $perPage): array
    {
        $qb = $this->searchQuery($site, $locale, $query);
        if ($qb === null) {
            return [];
        }
        $qb->orderBy('p.publishedAt', 'DESC')->addOrderBy('p.id', 'DESC');
        if ($perPage > 0) {
            $qb->setFirstResult(max(0, $page - 1) * $perPage)->setMaxResults($perPage);
        }

        return $qb->getQuery()->getResult();
    }

    public function countSearch(ServiceSite $site, string $locale, string $query): int
    {
        $qb = $this->searchQuery($site, $locale, $query);

        return $qb === null ? 0 : (int) $qb->select('COUNT(p.id)')->getQuery()->getSingleScalarResult();
    }

    private function searchQuery(ServiceSite $site, string $locale, string $query): ?\Doctrine\ORM\QueryBuilder
    {
        $words = self::searchWords($query);
        if ($words === []) {
            return null;
        }
        // ru без власного тексту падає на uk (як ServicePost::loc)
        $field = static fn (string $name): string => match ($locale) {
            'en' => 'p.' . $name . 'En',
            'ru' => sprintf("COALESCE(NULLIF(p.%1\$sRu, ''), p.%1\$sUk)", $name),
            default => 'p.' . $name . 'Uk',
        };
        $qb = $this->published($site, $locale);
        foreach ($words as $i => $word) {
            $qb->andWhere(sprintf('(%s LIKE :w%d OR %s LIKE :w%d OR %s LIKE :w%d)', $field('title'), $i, $field('lead'), $i, $field('desc'), $i))
                ->setParameter('w' . $i, '%' . addcslashes(mb_strtolower($word), '%_\\') . '%');
        }

        return $qb;
    }

    /**
     * Теги бренду, на які є опубліковані статті мовою $locale, найбільші першими (при рівній кількості — за id): [{tag, count}].
     * Лише активні теги, що існують цією мовою.
     *
     * @return list<array{tag: ServicePostTag, count: int}>
     */
    public function findPopularTags(ServiceSite $site, string $locale, int $limit): array
    {
        $counts = $this->countPublishedByTag($site, $locale);
        if ($counts === [] || $limit < 1) {
            return [];
        }
        $tags = $this->getEntityManager()->getRepository(ServicePostTag::class)->findBy(['site' => $site, 'active' => true, 'id' => array_keys($counts)]);
        $tags = array_values(array_filter($tags, static fn (ServicePostTag $t): bool => $t->existsIn($locale)));
        usort($tags, static fn (ServicePostTag $a, ServicePostTag $b): int => [$counts[$b->getId()], $a->getId()] <=> [$counts[$a->getId()], $b->getId()]);

        return array_map(static fn (ServicePostTag $t): array => ['tag' => $t, 'count' => $counts[$t->getId()]], \array_slice($tags, 0, $limit));
    }

    /**
     * Скільки опублікованих статей мовою $locale в кожного тегу сайту (лише теги, де є статті): поріг індексації сторінки
     * тегу (ServicePostTag::INDEX_MIN_POSTS) у sitemap.
     *
     * @return array<int, int> id тегу => кількість
     */
    public function countPublishedByTag(ServiceSite $site, string $locale): array
    {
        $rows = $this->published($site, $locale)
            ->select('t.id AS tag, COUNT(p.id) AS n')
            ->innerJoin('p.tags', 't')
            ->groupBy('t.id')
            ->getQuery()->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['tag']] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * Скільки опублікованих статей мовою $locale у кожній рубриці сайту (лише рубрики, де є статті).
     *
     * @return array<int, int> id рубрики => кількість
     */
    public function countPublishedByCategory(ServiceSite $site, string $locale): array
    {
        $rows = $this->published($site, $locale)
            ->select('IDENTITY(p.category) AS cat, COUNT(p.id) AS n')
            ->andWhere('p.category IS NOT NULL')
            ->groupBy('p.category')
            ->getQuery()->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['cat']] = (int) $row['n'];
        }
        // додаткові рубрики: стаття, в якої додаткова збігається з основною, двічі не рахується
        $extra = $this->published($site, $locale)
            ->select('c.id AS cat, COUNT(p.id) AS n')
            ->innerJoin('p.extraCategories', 'c')
            ->andWhere('p.category IS NULL OR p.category <> c')
            ->groupBy('c.id')
            ->getQuery()->getArrayResult();
        foreach ($extra as $row) {
            $out[(int) $row['cat']] = ($out[(int) $row['cat']] ?? 0) + (int) $row['n'];
        }

        return $out;
    }

    /**
     * Id рубрик, у яких є опубліковані статті мовою $locale як додаткові (ServicePost::$extraCategories): один запит для sitemap.
     *
     * @return list<int>
     */
    public function findExtraCategoryIds(ServiceSite $site, string $locale): array
    {
        $rows = $this->published($site, $locale)
            ->select('DISTINCT c.id AS cat')
            ->innerJoin('p.extraCategories', 'c')
            ->getQuery()->getArrayResult();

        return array_map(static fn (array $row): int => (int) $row['cat'], $rows);
    }

    /**
     * Попередня (старіша) й наступна (новіша) опублікована стаття бренду мовою $locale за датою публікації (при рівній
     * даті — за id). Немає сусіда — null.
     *
     * @return array{prev: ?ServicePost, next: ?ServicePost}
     */
    public function findAdjacent(ServiceSite $site, ServicePost $post, string $locale): array
    {
        $at = $post->getPublishedAt();
        if ($at === null || $post->getId() === null) {
            return ['prev' => null, 'next' => null];
        }
        $find = function (bool $older) use ($site, $post, $locale, $at): ?ServicePost {
            $dir = $older ? 'DESC' : 'ASC';

            return $this->published($site, $locale)
                ->andWhere($older ? '(p.publishedAt < :at OR (p.publishedAt = :at AND p.id < :id))' : '(p.publishedAt > :at OR (p.publishedAt = :at AND p.id > :id))')
                ->setParameter('at', $at)->setParameter('id', $post->getId())
                ->orderBy('p.publishedAt', $dir)->addOrderBy('p.id', $dir)
                ->setMaxResults(1)
                ->getQuery()->getOneOrNullResult();
        };

        return ['prev' => $find(true), 'next' => $find(false)];
    }

    /** Колонка лічильника переглядів мовою; невідома мова — null */
    public static function viewsColumn(string $locale): ?string
    {
        return match ($locale) {
            'uk' => 'views_uk',
            'ru' => 'views_ru',
            'en' => 'views_en',
            default => null,
        };
    }

    /** +1 до лічильника переглядів статті мовою (атомарно); false — невідома мова */
    public function hit(int $postId, string $locale): bool
    {
        $column = self::viewsColumn($locale);
        if ($column === null) {
            return false;
        }
        $this->getEntityManager()->getConnection()->executeStatement(sprintf('UPDATE service_post SET %1$s = %1$s + 1 WHERE id = ?', $column), [$postId]);

        return true;
    }

    /**
     * Найпопулярніші статті бренду мовою $locale за переглядами цією мовою за весь час; статті без переглядів у вибірку
     * не потрапляють.
     *
     * @return ServicePost[]
     */
    public function findPopular(ServiceSite $site, string $locale, int $limit): array
    {
        $field = match ($locale) {
            'ru' => 'p.viewsRu',
            'en' => 'p.viewsEn',
            default => 'p.viewsUk',
        };

        return $this->published($site, $locale)
            ->andWhere($field . ' > 0')
            ->orderBy($field, 'DESC')->addOrderBy('p.publishedAt', 'DESC')->addOrderBy('p.id', 'DESC')
            ->setMaxResults(max(1, $limit))
            ->getQuery()->getResult();
    }

    /** Опублікована стаття за id в межах бренду (маяк переглядів) */
    public function findOnePublishedById(ServiceSite $site, int $id): ?ServicePost
    {
        return $this->published($site, null)->andWhere('p.id = :id')->setParameter('id', $id)->setMaxResults(1)->getQuery()->getOneOrNullResult();
    }

    /**
     * «Обрані» статті для головної контентного сайту, свіжі першими.
     *
     * @return ServicePost[]
     */
    public function findFeatured(ServiceSite $site, string $locale, int $limit): array
    {
        return $this->published($site, $locale)
            ->andWhere('p.featured = true')
            ->orderBy('p.publishedAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()->getResult();
    }

    private function filtered(ServiceSite $site, string $locale, ?ServicePostCategory $category, ?ServiceAuthor $author, ?ServicePostTag $tag = null): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->published($site, $locale);
        if ($tag !== null) {
            $qb->andWhere(':tag MEMBER OF p.tags')->setParameter('tag', $tag);
        }
        if ($category !== null) {
            // основна рубрика або додаткова (ServicePost::$extraCategories)
            $qb->andWhere('(p.category = :cat OR :cat MEMBER OF p.extraCategories)')->setParameter('cat', $category);
        }
        if ($author !== null) {
            $qb->andWhere('p.author = :author')->setParameter('author', $author);
        }

        return $qb;
    }

    /** Опубліковані статті сайту (+ умова мови, якщо задано) */
    private function published(ServiceSite $site, ?string $locale): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->createQueryBuilder('p')
            ->where('p.site = :site')->setParameter('site', $site)
            ->andWhere('p.active = true')
            ->andWhere('p.publishedAt IS NOT NULL AND p.publishedAt <= :now')->setParameter('now', new \DateTimeImmutable());
        $cond = self::localeCondition($locale, 'p', $site->isMainlyRussian());
        if ($cond !== null) {
            $qb->andWhere($cond);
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
            'ru' => "(p.slugRu = :slug OR ((p.slugRu IS NULL OR p.slugRu = '') AND p.slugUk = :slug))"
                . ($site->isMainlyRussian() ? '' : " AND p.titleRu IS NOT NULL AND p.titleRu <> ''"),
            'en' => "(p.slugEn = :slug AND p.titleEn IS NOT NULL AND p.titleEn <> '')",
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

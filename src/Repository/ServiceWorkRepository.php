<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ServiceCity;
use App\Entity\ServiceItem;
use App\Entity\ServiceWork;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * @extends ServiceEntityRepository<ServiceWork>
 */
class ServiceWorkRepository extends ServiceEntityRepository
{
    /** @param array<string, string> $pages app.entity_pages: тип => префікс */
    public function __construct(
        ManagerRegistry $registry,
        #[Autowire('%app.entity_pages%')]
        private readonly array $pages = [],
    ) {
        parent::__construct($registry, ServiceWork::class);
    }

    /** Кейс зі слагом виходить із галерей лише коли пак увімкнув для кейсів публічну сторінку (app.entity_pages.work). */
    private function pagedKindOn(): bool
    {
        return \is_string($this->pages['work'] ?? null) && $this->pages['work'] !== '';
    }

    /**
     * Активний кейс за слагом у мові: порожній slugRu/En/Es = uk-слаг. Робота без міста показується в усіх містах.
     */
    public function findOneLiveBySlug(ServiceCity $city, string $slug, string $locale): ?ServiceWork
    {
        $condition = match ($locale) {
            'en' => '(w.slugEn = :slug OR (w.slugEn IS NULL AND w.slugUk = :slug))',
            'es' => '(w.slugEs = :slug OR (w.slugEs IS NULL AND w.slugUk = :slug))',
            'ru' => '(w.slugRu = :slug OR (w.slugRu IS NULL AND w.slugUk = :slug))',
            default => 'w.slugUk = :slug',
        };

        return $this->createQueryBuilder('w')
            ->where('w.active = true')
            ->andWhere($condition)->setParameter('slug', $slug)
            ->andWhere('w.city = :city OR w.city IS NULL')->setParameter('city', $city)
            ->orderBy('w.id', 'ASC')->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();
    }

    /**
     * Кейси зі сторінкою (є slug) для sitemap міста.
     *
     * @return list<ServiceWork>
     */
    public function findLivePages(ServiceCity $city): array
    {
        return $this->createQueryBuilder('w')
            ->where('w.active = true')->andWhere('w.slugUk IS NOT NULL')
            ->andWhere('w.city = :city OR w.city IS NULL')->setParameter('city', $city)
            ->orderBy('w.position', 'ASC')->addOrderBy('w.id', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * Роботи для сторінки послуги: спершу прив'язані саме до неї, далі -
     * загальні кадри. Фото без прив'язки до міста показуємо всюди: зйомок
     * мало, і краще показати справжню роботу з іншого міста, ніж порожній
     * блок.
     *
     * @return ServiceWork[]
     */
    public function findForItem(ServiceItem $item, ServiceCity $city, int $limit = 6): array
    {
        $rows = $this->createQueryBuilder('w')
            ->where('w.active = true')
            // кейс зі сторінкою (є slug) — не кадр галереї, але лише коли такі сторінки ввімкнено
            ->andWhere($this->pagedKindOn() ? 'w.slugUk IS NULL' : '1 = 1')
            ->andWhere('w.item = :item OR w.item IS NULL')->setParameter('item', $item)
            ->andWhere('w.city = :city OR w.city IS NULL')->setParameter('city', $city)
            // CASE зі зв'язком напряму MySQL не дає порівняти з NULL,
            // тому сортуємо вже в PHP - вибірка тут у межах десятків рядків
            ->orderBy('w.position', 'ASC')->addOrderBy('w.id', 'DESC')
            ->getQuery()->getResult();

        usort($rows, static function (ServiceWork $a, ServiceWork $b) use ($item, $city): int {
            $rank = static fn (ServiceWork $w): int => ($w->getItem() === $item ? 0 : 2)
                + ($w->getCity() === $city ? 0 : 1);

            return $rank($a) <=> $rank($b);
        });

        return \array_slice($rows, 0, $limit);
    }

    /** Наскрізна галерея міста: усе, що не прив'язане до чужого міста.
     *
     * @return ServiceWork[]
     */
    public function findForCity(ServiceCity $city, int $limit = 12): array
    {
        return $this->createQueryBuilder('w')
            ->where('w.active = true')
            ->andWhere($this->pagedKindOn() ? 'w.slugUk IS NULL' : '1 = 1')
            ->andWhere('w.city = :city OR w.city IS NULL')->setParameter('city', $city)
            ->orderBy('w.position', 'ASC')->addOrderBy('w.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()->getResult();
    }
}

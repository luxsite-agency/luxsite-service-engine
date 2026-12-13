<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceDistrict;
use App\Repository\ServiceDistrictRepository;

/**
 * Блок локацій на сторінці послуги: кожен район — рівно одне посилання. Коли районів менше за ліміт зрізу (12),
 * findRotated докладав з початку списку ті самі записи — на cleaningservice.kiev.ua (5 районів) 3 показувались двічі
 * (13.12.2026). Вікно зсувається за id послуги, тож різні послуги починають з різних районів.
 */
final class DistrictLinksTest extends SeoTestCase
{
    /** Слаги районів апекса: фікстура ('district-<s>') + додані в тесті. */
    private array $slugs = [];

    private function addDistricts(int $count, bool $primary = false, string $prefix = 'dl'): void
    {
        $em = $this->em();
        $city = $this->city($this->apexCityId);
        for ($i = 1; $i <= $count; ++$i) {
            $slug = sprintf('%s-%02d-%s', $prefix, $i, $this->s);
            $em->persist((new ServiceDistrict())->setCity($city)->setSlugUk($slug)->setNameUk(sprintf('%s %02d', $prefix, $i))
                ->setPosition($i)->setIsPrimary($primary)->setActive(true));
            $this->slugs[] = $slug;
        }
        $em->flush();
        $em->clear();
    }

    /** @return array<string, int> слаг району апекса → скільки разів він посилається з блоку локацій сторінки */
    private function linkCounts(string $html): array
    {
        $all = array_merge(['district-' . $this->s], $this->slugs);
        $counts = array_fill_keys($all, 0);
        preg_match_all('~<div class="chips">(.*?)</div>~s', $html, $blocks);
        foreach ($blocks[1] as $block) {
            preg_match_all('~href="[^"]*/([^/"]+)/"~', $block, $m);
            foreach ($m[1] as $slug) {
                if (isset($counts[$slug])) {
                    ++$counts[$slug];
                }
            }
        }

        return $counts;
    }

    public function testServicePageLinksEachDistrictOnce(): void
    {
        // як на cleaningservice: 2 офіційні райони + 3 звичайні (разом із районом фікстури) — менше за ліміт 12
        $this->addDistricts(2, true, 'dlp');
        $this->addDistricts(2);

        $html = (string) $this->http('GET', 'https://' . $this->apex . '/services/item-' . $this->s . '/')->getContent();

        $counts = $this->linkCounts($html);
        self::assertSame(array_fill_keys(array_keys($counts), 1), $counts, 'кожен район — рівно одне посилання, без дублів і пропусків');
    }

    public function testRotatedSliceIsUniqueWhenFewerThanLimit(): void
    {
        $this->addDistricts(2); // 3 звичайні райони разом із фікстурою
        $repo = static::getContainer()->get(ServiceDistrictRepository::class);
        $city = $this->city($this->apexCityId);

        foreach ([0, 1, 2, 7, 14] as $offset) {
            $ids = array_map(static fn (ServiceDistrict $d): int => (int) $d->getId(), $repo->findRotated($city, $offset, 12));
            self::assertCount(3, $ids, "зсув $offset: усі 3 райони");
            self::assertSame($ids, array_values(array_unique($ids)), "зсув $offset: без повторів");
        }
    }

    public function testRotatedSliceKeepsWindowWhenMoreThanLimit(): void
    {
        $this->addDistricts(14); // 15 звичайних разом із фікстурою (позиція 0)
        $repo = static::getContainer()->get(ServiceDistrictRepository::class);
        $city = $this->city($this->apexCityId);

        $a = array_map(static fn (ServiceDistrict $d): string => (string) $d->getSlugUk(), $repo->findRotated($city, 0, 12));
        $b = array_map(static fn (ServiceDistrict $d): string => (string) $d->getSlugUk(), $repo->findRotated($city, 10, 12));
        self::assertCount(12, $a);
        self::assertSame($a, array_values(array_unique($a)));
        self::assertCount(12, $b);
        self::assertSame($b, array_values(array_unique($b)), 'вікно з переходом через кінець списку без повторів');
        self::assertNotSame($a[0], $b[0], 'різний зсув — різний перший район');
    }
}

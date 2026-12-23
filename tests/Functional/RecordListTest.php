<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServicePage;
use App\Entity\ServicePost;
use App\Entity\ServiceReview;
use App\Entity\ServiceTeamMember;
use App\Entity\ServiceWork;
use App\EventSubscriber\ServiceHostSubscriber;
use App\ServiceSite\RecordList;
use App\ServiceSite\RelationManager;
use App\Tests\Support\RecordListKernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

/** Twig record_list(): видимість (сайт, місто, активність, мова), фільтр за полем і зв'язком, сортування, сторінки */
final class RecordListTest extends SeoTestCase
{
    /** @var list<int> */
    private array $works = [];

    protected static function getKernelClass(): string
    {
        return RecordListKernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $em = $this->em();
        $site = $this->site();
        $apex = $this->city($this->apexCityId);
        $branch = $this->city($this->branchCityId);
        foreach ([['b', '-3 day', true], ['c', '-2 day', true], ['future', '+1 day', true], ['off', '-1 day', false]] as [$slug, $when, $active]) {
            $em->persist((new ServicePost())->setSite($site)->setSlugUk($slug . '-' . $this->s)->setTitleUk('Стаття ' . $slug)
                ->setActive($active)->setPublishedAt(new \DateTimeImmutable($when))->setExtra($slug === 'b' ? ['level' => ['data' => 'pro']] : []));
        }
        foreach ([['Апекс', $apex, true], ['Філія', $branch, true], ['Усюди', null, true], ['Вимкнений', $apex, false]] as [$title, $city, $active]) {
            $work = (new ServiceWork())->setCity($city)->setTitleUk($title . ' ' . $this->s)->setActive($active);
            $em->persist($work);
            $em->flush();
            $this->works[] = (int) $work->getId();
        }
        $em->persist((new ServiceTeamMember())->setCity($apex)->setNameUk('Анна')->setActive(true));
        $em->persist((new ServiceTeamMember())->setCity($branch)->setNameUk('Борис')->setActive(true));
        $em->persist((new ServiceReview())->setCity($apex)->setAuthorUk('Віра')->setTextUk('Добре')->setStars(4)->setActive(true));
        $parent = (new ServicePage())->setSite($site)->setSlugUk('team-' . $this->s)->setTitleUk('Команда');
        $em->persist($parent);
        $em->persist((new ServicePage())->setSite($site)->setParent($parent)->setSlugUk('ann-' . $this->s)->setTitleUk('Анна'));
        $em->flush();
        $em->clear();
    }

    protected function tearDown(): void
    {
        $this->db()->executeStatement("DELETE FROM service_relation WHERE from_type = 'post' AND from_id = ?", [$this->postId]);
        // кейс без міста не зникає каскадом разом із сайтом
        foreach ($this->works as $id) {
            $this->db()->executeStatement('DELETE FROM service_work WHERE id = ?', [$id]);
        }
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return list<string>
     */
    private function titles(string $type, array $options = [], ?int $cityId = null, string $locale = 'uk'): array
    {
        $result = $this->find($type, $options, $cityId, $locale);

        return array_map(fn (object $r): string => str_replace(' ' . $this->s, '', (string) match (true) {
            $r instanceof ServiceReview => $r->getAuthorUk(),
            $r instanceof ServiceTeamMember => $r->getNameUk(),
            default => $r->getTitleUk(),
        }), $result['items']);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{items: list<object>, total: int, page: int, pages: int}
     */
    private function find(string $type, array $options = [], ?int $cityId = null, string $locale = 'uk'): array
    {
        $stack = static::getContainer()->get(RequestStack::class);
        $request = Request::create('https://' . $this->apex . '/');
        $request->attributes->set(ServiceHostSubscriber::ATTR_SITE, $this->site());
        $request->attributes->set(ServiceHostSubscriber::ATTR_CITY, $this->city($cityId ?? $this->apexCityId));
        $stack->push($request);
        try {
            return static::getContainer()->get(RecordList::class)->find($type, $options, $locale);
        } finally {
            $stack->pop();
        }
    }

    public function testVisibilityPerType(): void
    {
        self::assertSame(['Пост', 'Стаття c', 'Стаття b'], $this->titles('post'), 'лише опубліковані активні, новіші першими');
        self::assertEqualsCanonicalizing(['Апекс', 'Усюди'], $this->titles('work'));
        self::assertEqualsCanonicalizing(['Філія', 'Усюди'], $this->titles('work', [], $this->branchCityId));
        self::assertSame(['Борис'], $this->titles('member', [], $this->branchCityId));
        self::assertSame(['Віра'], $this->titles('review'));
        self::assertSame([], $this->titles('review', [], $this->branchCityId));
        self::assertEqualsCanonicalizing(['Послуга', 'Лише апекс'], $this->titles('item'));
        self::assertSame(['Послуга'], $this->titles('item', [], $this->branchCityId), 'прихована в місті');
        self::assertSame(['Категорія'], $this->titles('category'));
        self::assertEqualsCanonicalizing(['Команда', 'Анна'], $this->titles('page'));
        self::assertSame([], $this->titles('post', [], null, 'en'), 'без перекладу на /en/ нема');
        self::assertSame([], $this->titles('item', [], null, 'en'));
        self::assertSame([], $this->titles('category', [], null, 'en'));
    }

    public function testWhereSortPaginationAndExclude(): void
    {
        self::assertSame(['Стаття b'], $this->titles('post', ['where' => ['level' => 'pro']]), 'додаткове поле паку');
        self::assertSame(['Стаття c'], $this->titles('post', ['where' => ['title' => ['Стаття c', 'нема']]]));
        $parent = $this->find('page', ['where' => ['slugUk' => 'team-' . $this->s]])['items'][0];
        self::assertSame(['Анна'], $this->titles('page', ['where' => ['parent' => $parent]]));
        self::assertSame(['Команда'], $this->titles('page', ['where' => ['parent' => null]]));
        self::assertSame(['Стаття c', 'Стаття b', 'Пост'], $this->titles('post', ['sort' => '-title']));

        $second = $this->find('post', ['sort' => 'title', 'limit' => 2, 'page' => 2]);
        self::assertSame([3, 2, 2], [$second['total'], $second['page'], $second['pages']]);
        self::assertCount(1, $second['items']);
        self::assertSame([], $this->titles('post', ['limit' => 2, 'page' => 3]));

        $current = $this->find('post')['items'][0];
        self::assertSame(['Стаття c', 'Стаття b'], $this->titles('post', ['exclude' => $current]));
    }

    public function testRelationFilterAndErrors(): void
    {
        $post = $this->em()->find(ServicePost::class, $this->postId);
        static::getContainer()->get(RelationManager::class)->set($post, 'post_items', [$this->hiddenItemId, $this->itemId]);
        $post = $this->em()->find(ServicePost::class, $this->postId);
        self::assertSame(['Лише апекс', 'Послуга'], $this->titles('item', ['related' => ['post_items' => $post]]), 'порядок зв\'язку');
        self::assertSame(['Послуга'], $this->titles('item', ['related' => ['post_items' => $post]], $this->branchCityId));
        $item = $this->em()->find(\App\Entity\ServiceItem::class, $this->itemId);
        self::assertSame(['Пост'], $this->titles('post', ['related' => ['item_posts' => $item]]), 'зворотний бік');

        foreach ([['nope', []], ['post', ['where' => ['nope' => 1]]], ['post', ['related' => ['post_items' => $post]]], ['post', ['order' => 'x']]] as [$type, $options]) {
            try {
                $this->find($type, $options);
                self::fail('очікувалась помилка: ' . $type);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('record_list', $e->getMessage());
            }
        }
    }

    public function testTwigFunction(): void
    {
        $twig = static::getContainer()->get(Environment::class);
        // без запиту сайту — порожньо, а не чужі записи
        self::assertSame('0/1', $twig->createTemplate("{% set l = record_list('post', {limit: 2}) %}{{ l.total }}/{{ l.pages }}")->render());
    }
}

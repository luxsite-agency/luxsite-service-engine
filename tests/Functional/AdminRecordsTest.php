<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceCity;
use App\Entity\ServicePage;
use App\Entity\ServiceSite;
use App\Entity\ServiceTeamMember;
use App\ServiceSite\CustomFields;
use App\ServiceSite\RecordPicker;
use App\Tests\Support\BlocksAdminKernel;

/** Поле records (люди прямо в блоці), меню «Глобальні блоки», форма учасника команди з блоками. */
final class AdminRecordsTest extends SeoTestCase
{
    protected static function getKernelClass(): string
    {
        return BlocksAdminKernel::class;
    }

    protected function tearDown(): void
    {
        $this->db()->executeStatement('DELETE FROM service_site WHERE slug = ?', ['other-' . $this->s]);
        parent::tearDown();
    }

    private function member(string $name, ?ServiceCity $city = null, bool $active = true): ServiceTeamMember
    {
        $m = (new ServiceTeamMember())->setCity($city ?? $this->city($this->apexCityId))->setNameUk($name)->setActive($active);
        $this->em()->persist($m);

        return $m;
    }

    public function testPickedRecordsKeepOrderAndSkipDisabledAndForeign(): void
    {
        $em = $this->em();
        $foreignSite = (new ServiceSite())->setSlug('other-' . $this->s)->setName('Інший')->setApexDomain('other-' . $this->s . '.example');
        $em->persist($foreignSite);
        $foreignCity = (new ServiceCity())->setSite($foreignSite)->setHost('other-' . $this->s . '.example')->setSlug('main')->setIsApex(true)->setNameNomUk('Чуже');
        $em->persist($foreignCity);
        $a = $this->member('Анна');
        $b = $this->member('Борис');
        $off = $this->member('Вимкнений', null, false);
        $foreign = $this->member('Чужий', $foreignCity);
        $em->flush();

        $fields = static::getContainer()->get(CustomFields::class);
        $picker = static::getContainer()->get(RecordPicker::class);
        $ids = array_map(static fn (ServiceTeamMember $m): string => (string) $m->getId(), [$b, $off, $foreign, $a]);
        $node = ['data' => [['type' => ['data' => 'team'], 'fields' => ['data' => ['people' => ['data' => [...$ids, '999999']]]]]]];
        $page = (new ServicePage())->setSite($this->site())->setSlugUk('p-' . $this->s)->setTitleUk('П')->setExtra(['layout' => $node]);

        $people = $fields->valueOf($page, 'layout', 'uk')[0]['data']['people'];
        self::assertSame('member:' . $ids[0], $people[0]);
        $request = \Symfony\Component\HttpFoundation\Request::create('https://' . $this->apex . '/');
        $request->attributes->set('service_site', $this->site());
        $stack = static::getContainer()->get('request_stack');
        $stack->push($request);
        $request->attributes->set(\App\EventSubscriber\ServiceHostSubscriber::ATTR_SITE, $this->site());
        self::assertSame(['Борис', 'Анна'], array_map(static fn (ServiceTeamMember $m): string => $m->getNameUk(), $picker->records($people, 'uk')));
        // на міському хості іншого міста людей апексу нема
        $request->attributes->set(\App\EventSubscriber\ServiceHostSubscriber::ATTR_CITY, $this->city($this->branchCityId));
        self::assertSame([], $picker->records($people, 'uk'));
        $request->attributes->set(\App\EventSubscriber\ServiceHostSubscriber::ATTR_CITY, $this->city($this->apexCityId));
        self::assertCount(2, $picker->records($people, 'uk'));
        $stack->pop();

        self::assertSame((string) $a->getId(), $picker->idBySlug('member', 'Анна', $this->site()), 'без слага — за іменем');
        $seeded = $fields->seedNode($fields->definition('page', 'layout'), [['type' => 'team', 'data' => ['people' => ['Борис', 'Анна']]]], ['uk']);
        $mapped = $fields->mapRecords('page', ['layout' => $seeded], fn (string $of, array $v): array => array_map(fn (string $s): string => $picker->idBySlug($of, substr($s, 1), $this->site()), $v));
        self::assertSame([(string) $b->getId(), (string) $a->getId()], $mapped['layout']['data'][0]['fields']['data']['people']['data']);
    }

    public function testDraftAndScheduledPostsStayHidden(): void
    {
        $em = $this->em();
        $refs = [];
        foreach (['live' => '-1 day', 'later' => '+1 day', 'draft' => null] as $slug => $when) {
            $post = (new \App\Entity\ServicePost())->setSite($this->site())->setSlugUk($slug . '-' . $this->s)->setTitleUk($slug)
                ->setPublishedAt($when === null ? null : new \DateTimeImmutable($when));
            $em->persist($post);
            $em->flush();
            $refs[] = 'post:' . $post->getId();
        }

        $found = static::getContainer()->get(RecordPicker::class)->records($refs, 'uk');
        self::assertSame(['live'], array_map(static fn (\App\Entity\ServicePost $p): string => $p->getTitleUk(), $found));
    }

    public function testMenuUsageListAndMemberBlocks(): void
    {
        $em = $this->em();
        $m = $this->member('Анна');
        $em->flush();
        $shared = (new ServicePage())->setSite($this->site())->setSlugUk('shared-blocks')->setTitleUk('Спільні блоки')->setExtra(['layout' => ['data' => [
            ['type' => ['data' => 'team'], 'name' => ['data' => 'Люди'], 'fields' => ['data' => ['people' => ['data' => [(string) $m->getId()]]]]],
        ]]]);
        $page = (new ServicePage())->setSite($this->site())->setSlugUk('u-' . $this->s)->setTitleUk('Сторінка з людьми')->setExtra(['layout' => ['data' => [['shared' => ['data' => 'Люди']]]]]);
        $em->persist($shared);
        $em->persist($page);
        $em->flush();
        [$sharedId, $pageId, $memberId] = [(int) $shared->getId(), (int) $page->getId(), (int) $m->getId()];
        $em->clear();

        $this->login($this->adminHost, $this->moderatorEmail, $this->password);
        $r = $this->http('GET', 'https://' . $this->adminHost . '/admin/service-page/' . $sharedId . '/edit');
        self::assertSame(200, $r->getStatusCode());
        $html = (string) $r->getContent();
        self::assertStringContainsString('Глобальні блоки', $html);
        self::assertMatchesRegularExpression('~Стоїть на: <a href="[^"]*/service-page/' . $pageId . '/edit">Сторінка з людьми</a>~u', $html);
        self::assertStringContainsString('data-records-picker', $html);
        self::assertMatchesRegularExpression('~<h1[^>]*>\s*(<[^>]+>\s*)*Глобальні блоки~u', $html);

        $member = (string) $this->http('GET', 'https://' . $this->adminHost . '/admin/service-team-member/' . $memberId . '/edit')->getContent();
        self::assertStringContainsString('name="ServiceTeamMember[extraPlain][quote][uk]"', $member);
        self::assertStringContainsString('__blk', $member, 'вкладка «Блоки»');
        self::assertStringContainsString('Учасник команди', $member);

        $list = (string) $this->http('GET', 'https://' . $this->adminHost . '/admin/service-page')->getContent();
        self::assertStringContainsString('Заголовок uk', $list, 'колонка зберігає назву блока полів');
        self::assertStringContainsString('<слаг>', html_entity_decode($list, \ENT_QUOTES | \ENT_HTML5), 'підказка шапки не губить «<слаг>»');
    }
}

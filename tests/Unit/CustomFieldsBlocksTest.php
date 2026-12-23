<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\ServicePage;
use App\Entity\ServiceSite;
use App\ServiceSite\CustomFields;
use App\ServiceSite\ExtraTree;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;

/** Поле blocks (список блоків, глобальні блоки), show_if і localized для image/select/list/link.url. */
final class CustomFieldsBlocksTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function config(): array
    {
        return ['page' => [
            ['key' => 'layout', 'type' => 'blocks', 'shared' => ['page' => 'shared-blocks'], 'types' => [
                ['key' => 'hero', 'label' => ['uk' => 'Герой'], 'fields' => [
                    ['key' => 'title', 'type' => 'text', 'localized' => true],
                    ['key' => 'mode', 'type' => 'select', 'options' => ['image' => 'Картинка', 'text' => 'Текст']],
                    ['key' => 'image', 'type' => 'image', 'localized' => true, 'show_if' => ['field' => 'mode', 'equals' => 'image']],
                    ['key' => 'note', 'type' => 'text', 'show_if' => ['field' => 'mode', 'in' => ['text']]],
                ]],
                ['key' => 'faq', 'fields' => [
                    ['key' => 'items', 'type' => 'list', 'localized' => true, 'fields' => [['key' => 'q', 'type' => 'text']]],
                    ['key' => 'cta', 'type' => 'link', 'localized' => true],
                ]],
            ]],
        ]];
    }

    private function node(CustomFields $f, array $blocks): array
    {
        $def = $f->definition('page', 'layout') ?? self::fail('no def');
        $node = $f->seedNode($def, $blocks, ['uk', 'ru']);

        return $node ?? self::fail('empty');
    }

    public function testResolveFiltersDisabledAndLanguagesAndHidesByShowIf(): void
    {
        $f = new CustomFields(self::config());
        $page = (new ServicePage())->setExtra(['layout' => $this->node($f, [
            ['type' => 'hero', 'name' => 'Головний', 'data' => ['title' => ['uk' => 'Привіт', 'ru' => 'Привет'], 'mode' => 'image', 'image' => ['uk' => '/a-uk.jpg', 'ru' => '/a-ru.jpg'], 'note' => 'сховати']],
            ['type' => 'hero', 'disabled' => true, 'data' => ['title' => 'Вимкнений']],
            ['type' => 'faq', 'langs' => ['uk'], 'data' => ['items' => ['uk' => [['q' => 'Питання']]]]],
        ])]);

        $uk = $f->valueOf($page, 'layout', 'uk');
        self::assertSame(['hero', 'faq'], array_column($uk, 'type'));
        self::assertSame('Головний', $uk[0]['name']);
        self::assertSame(['title' => 'Привіт', 'mode' => 'image', 'image' => '/a-uk.jpg'], $uk[0]['data'], 'note прихована show_if, image — мовна');
        self::assertSame([['q' => 'Питання']], $uk[1]['data']['items']);

        $ru = $f->valueOf($page, 'layout', 'ru');
        self::assertSame(['hero'], array_column($ru, 'type'), 'faq тільки uk, вимкнений не показується');
        self::assertSame('/a-ru.jpg', $ru[0]['data']['image']);
        self::assertSame('Привет', $ru[0]['data']['title']);
    }

    public function testLocalizedListLinkAndLegacyPlainValue(): void
    {
        $f = new CustomFields(self::config());
        $page = (new ServicePage())->setExtra(['layout' => $this->node($f, [
            ['type' => 'faq', 'data' => [
                'items' => ['uk' => [['q' => 'A'], ['q' => 'B']], 'ru' => [['q' => 'А']]],
                'cta' => ['url' => ['uk' => '/uk/', 'ru' => '/ru/'], 'title' => ['uk' => 'Дзвінок']],
            ]],
        ])]);
        $ru = $f->valueOf($page, 'layout', 'ru')[0]['data'];
        self::assertSame([['q' => 'А']], $ru['items'], 'своя кількість рядків для ru');
        self::assertSame('/ru/', $ru['cta']['url']);
        self::assertSame([['q' => 'A'], ['q' => 'B']], $f->valueOf($page, 'layout', 'uk')[0]['data']['items']);

        // значення, збережене до localized: true, лишається одним на всі мови
        $legacy = ['data' => [['q' => ['uk' => 'Старе']]]];
        $def = $f->definition('page', 'layout')['fields'][1]['fields'][0];
        self::assertSame([['q' => 'Старе']], $f->resolve($def, $legacy, 'ru'));
    }

    public function testSharedBlockComesFromServicePage(): void
    {
        $site = new ServiceSite();
        $cfg = self::config();
        $probe = new CustomFields($cfg);
        $shared = (new ServicePage())->setSite($site)->setExtra(['layout' => $this->node($probe, [
            ['type' => 'hero', 'name' => 'Спільний', 'data' => ['title' => 'З глобального']],
            ['type' => 'hero', 'name' => 'Вимкнений глобальний', 'disabled' => true, 'data' => ['title' => 'x']],
        ])]);
        $repo = $this->createMock(EntityRepository::class);
        $repo->expects(self::once())->method('findOneBy')->with(['site' => $site, 'slugUk' => 'shared-blocks'])->willReturn($shared);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->with(ServicePage::class)->willReturn($repo);
        $f = new CustomFields($cfg, $em);

        $page = (new ServicePage())->setSite($site)->setExtra(['layout' => $this->node($f, [
            ['shared' => 'Спільний'],
            ['shared' => 'Вимкнений глобальний'],
            ['shared' => 'Нема такого'],
        ])]);
        $blocks = $f->valueOf($page, 'layout', 'uk');
        self::assertCount(1, $blocks);
        self::assertSame('Спільний', $blocks[0]['shared']);
        self::assertSame('hero', $blocks[0]['type']);
        self::assertSame('З глобального', $blocks[0]['data']['title']);
        $f->valueOf($page, 'layout', 'ru'); // кеш: findOneBy лише раз
    }

    public function testSeedRejectsUnknownBlockTypeAndSharedWithoutConfig(): void
    {
        $f = new CustomFields(self::config());
        $def = $f->definition('page', 'layout') ?? self::fail('no def');
        try {
            $f->seedNode($def, [['type' => 'nope']], ['uk']);
            self::fail('expected');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('невідомий', $e->getMessage());
        }
        foreach ([[['shared' => 'z', 'type' => 'hero']], [['type' => 'faq', 'langs' => ['pl']]]] as $bad) {
            try {
                $f->seedNode($def, $bad, ['uk']);
                self::fail('expected');
            } catch (\RuntimeException) {
                self::assertTrue(true);
            }
        }
        $plain = new CustomFields(['page' => [['key' => 'l', 'type' => 'blocks', 'types' => [['key' => 'a', 'fields' => [['key' => 'x']]]]]]]);
        $this->expectException(\RuntimeException::class);
        $plain->seedNode($plain->definition('page', 'l'), [['shared' => 'z']], ['uk']);
    }

    public function testInvalidConfig(): void
    {
        foreach ([
            ['key' => 'a', 'type' => 'blocks'],
            ['key' => 'a', 'type' => 'blocks', 'types' => [['key' => 'x', 'fields' => [['key' => 'f']]], ['key' => 'x', 'fields' => [['key' => 'f']]]]],
            ['key' => 'a', 'type' => 'blocks', 'shared' => [], 'types' => [['key' => 'x', 'fields' => [['key' => 'f']]]]],
            ['key' => 'a', 'type' => 'text', 'show_if' => ['equals' => 'x']],
        ] as $field) {
            try {
                new CustomFields(['page' => [$field]]);
                self::fail('expected ' . json_encode($field));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testPickKeyFollowsPickRules(): void
    {
        self::assertSame('uk', ExtraTree::pickKey(['uk' => 'a'], 'ru'));
        self::assertSame('ru', ExtraTree::pickKey(['uk' => 'a', 'ru' => 'b'], 'ru'));
        self::assertNull(ExtraTree::pickKey(['uk' => 'a'], 'en'));
        self::assertSame('en', ExtraTree::pickKey(['uk' => 'a', 'en' => 'c'], 'en'));
    }

    /** @return array{0: CustomFields, 1: ServicePage, 2: ServicePage} */
    private function sharedSetup(): array
    {
        $site = new ServiceSite();
        $shared = (new ServicePage())->setSite($site)->setSlugUk('shared-blocks')->setTitleUk('Спільні блоки')->setExtra(['layout' => ['data' => [
            ['type' => ['data' => 'hero'], 'name' => ['data' => 'Спільний'], 'fields' => ['data' => ['title' => ['uk' => 'З глобального']]]],
        ]]]);
        $repo = $this->createMock(EntityRepository::class);
        $repo->method('findOneBy')->willReturn($shared);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->with(ServicePage::class)->willReturn($repo);
        $page = (new ServicePage())->setSite($site)->setSlugUk('about');

        return [new CustomFields(self::config(), $em), $shared, $page];
    }

    public function testMakeSharedMovesBlockToServicePageAndLeavesReference(): void
    {
        [$f, $shared, $page] = $this->sharedSetup();
        $page->setExtra(['layout' => ['data' => [[
            'type' => ['data' => 'faq'], 'name' => ['data' => 'Питання'], 'make_shared' => ['data' => '1'], 'langs' => ['data' => ['uk']],
            'fields' => ['data' => ['cta' => ['data' => ['url' => ['data' => '/x']]]]],
        ]]]]);

        $msgs = $f->applyBlockActions($page, 'page');

        self::assertSame('success', $msgs[0][0]);
        $row = $page->getExtra()['layout']['data'][0];
        self::assertSame(['shared' => ['data' => 'Питання'], 'langs' => ['data' => ['uk']]], $row, 'у записі лишилось посилання без прапорців і полів');
        $list = $shared->getExtra()['layout']['data'];
        self::assertCount(2, $list);
        self::assertSame('Питання', $list[1]['name']['data']);
        self::assertSame('faq', $list[1]['type']['data']);
        self::assertSame('/x', $list[1]['fields']['data']['cta']['data']['url']['data'], 'дані перенесено');
    }

    public function testMakeSharedNeedsUniqueNameAndType(): void
    {
        [$f, $shared, $page] = $this->sharedSetup();
        $rows = [
            ['type' => ['data' => 'faq'], 'make_shared' => ['data' => '1']],
            ['type' => ['data' => 'faq'], 'name' => ['data' => 'Спільний'], 'make_shared' => ['data' => '1']],
        ];
        $page->setExtra(['layout' => ['data' => $rows]]);

        $msgs = $f->applyBlockActions($page, 'page');

        self::assertSame(['warning', 'warning'], array_column($msgs, 0));
        $out = $page->getExtra()['layout']['data'];
        self::assertArrayNotHasKey('make_shared', $out[0], 'прапорець не зберігається');
        self::assertSame('faq', $out[1]['type']['data'], 'блок лишився власним');
        self::assertCount(1, $shared->getExtra()['layout']['data'], 'службова сторінка не змінилась');
    }

    public function testMakeOwnCopiesSharedDataAndDropsReference(): void
    {
        [$f, , $page] = $this->sharedSetup();
        $page->setExtra(['layout' => ['data' => [['shared' => ['data' => 'Спільний'], 'make_own' => ['data' => '1'], 'langs' => ['data' => ['ru']]]]]]);

        $msgs = $f->applyBlockActions($page, 'page');

        self::assertSame('success', $msgs[0][0]);
        $row = $page->getExtra()['layout']['data'][0];
        self::assertArrayNotHasKey('shared', $row);
        self::assertSame('hero', $row['type']['data']);
        self::assertSame('Спільний', $row['name']['data']);
        self::assertSame('З глобального', $row['fields']['data']['title']['uk']);
        self::assertSame(['ru'], $row['langs']['data'], 'мови запису збережено');
    }

    public function testActionsAreIgnoredOnTheSharedPageItself(): void
    {
        [$f, $shared] = $this->sharedSetup();
        self::assertTrue($f->isSharedPage($shared, 'page'));
        $row = ['type' => ['data' => 'faq'], 'name' => ['data' => 'Новий'], 'make_shared' => ['data' => '1']];
        $shared->setExtra(['layout' => ['data' => [$row]]]);

        $f->applyBlockActions($shared, 'page');

        self::assertArrayNotHasKey('make_shared', $shared->getExtra()['layout']['data'][0]);
        self::assertCount(1, $shared->getExtra()['layout']['data']);
    }
}

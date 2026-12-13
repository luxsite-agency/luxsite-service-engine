<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\ServicePage;
use App\ServiceSite\CustomFields;
use App\ServiceSite\ExtraTree;
use PHPUnit\Framework\TestCase;

/** Типи додаткових полів і вкладені list/group (app.custom_fields): опис, значення, показ, seed. */
final class CustomFieldsNestedTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function config(): array
    {
        return ['page' => [
            ['key' => 'kind', 'type' => 'select', 'label' => ['uk' => 'Тип'], 'options' => ['seo' => 'SEO', 'smm' => ['label' => ['uk' => 'SMM']]]],
            ['key' => 'note', 'type' => 'textarea', 'localized' => true, 'label' => ['uk' => 'Нотатка']],
            ['key' => 'cta', 'type' => 'link', 'label' => ['uk' => 'Кнопка']],
            ['key' => 'faq', 'type' => 'group', 'label' => ['uk' => 'FAQ'], 'fields' => [
                ['key' => 'title', 'type' => 'text', 'localized' => true],
                ['key' => 'image', 'type' => 'image'],
                ['key' => 'items', 'type' => 'list', 'fields' => [
                    ['key' => 'question', 'type' => 'text', 'localized' => true],
                    ['key' => 'answer', 'type' => 'html', 'localized' => true],
                    ['key' => 'tags', 'type' => 'list', 'fields' => [['key' => 'name', 'type' => 'text']]],
                ]],
            ]],
            ['key' => 'shots', 'type' => 'gallery', 'label' => ['uk' => 'Фото']],
        ]];
    }

    private function def(string $key): array
    {
        return (new CustomFields(self::config()))->definition('page', $key) ?? self::fail('no def ' . $key);
    }

    public function testOldDefinitionStaysTextAndLinkGetsFixedSubfields(): void
    {
        $f = new CustomFields(['item' => [['key' => 'tonnage']]]);
        self::assertSame('text', $f->definitions('item')[0]['type']);
        self::assertSame(['url', 'title', 'target'], array_column($this->def('cta')['fields'], 'key'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidConfigs(): iterable
    {
        yield 'невідомий тип' => [['key' => 'a', 'type' => 'wysiwyg']];
        yield 'list без fields' => [['key' => 'a', 'type' => 'list']];
        yield 'select без options' => [['key' => 'a', 'type' => 'select']];
        yield 'підключ data' => [['key' => 'a', 'type' => 'group', 'fields' => [['key' => 'data']]]];
        yield 'повтор підключа' => [['key' => 'a', 'type' => 'group', 'fields' => [['key' => 'x'], ['key' => 'x']]]];
        yield 'глибоко: поганий ключ' => [['key' => 'a', 'type' => 'list', 'fields' => [['key' => 'b', 'type' => 'list', 'fields' => [['key' => 'Bad']]]]]];
    }

    /** @param array<string, mixed> $field */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidConfigs')]
    public function testInvalidConfigIsRejected(array $field): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CustomFields(['page' => [$field]]);
    }

    public function testSetExtraKeepsNestedStructureAndDropsEmpties(): void
    {
        $page = (new ServicePage())->setExtra([
            'faq' => ['data' => [
                'title' => ['uk' => ' Питання ', 'ru' => ''],
                'items' => ['data' => [
                    ['question' => ['uk' => 'Q1'], 'tags' => ['data' => [['name' => ['uk' => 't1']], ['name' => ['uk' => ' ']]]]],
                    ['question' => ['uk' => ''], 'answer' => ['uk' => '']],
                ]],
            ]],
            'empty' => ['data' => [['x' => ['uk' => '']]]],
            'bad' => 'string',
        ]);
        self::assertSame([
            'faq' => ['data' => [
                'title' => ['uk' => 'Питання'],
                'items' => ['data' => [['question' => ['uk' => 'Q1'], 'tags' => ['data' => [['name' => ['uk' => 't1']]]]]]],
            ]],
        ], $page->getExtra());
    }

    public function testExtraDataResolvesLocaleAtAnyDepth(): void
    {
        $page = (new ServicePage())->setExtra([
            'faq' => ['data' => [
                'title' => ['uk' => 'Заголовок', 'ru' => 'Заголовок ru'],
                'items' => ['data' => [
                    ['question' => ['uk' => 'Питання 1', 'ru' => 'Вопрос 1'], 'answer' => ['uk' => '<p>Так</p>'], 'tags' => ['data' => [['name' => ['uk' => 'a']], ['name' => ['uk' => 'b']]]]],
                    ['question' => ['uk' => 'Питання 2']],
                ]],
            ]],
            'kind' => ['data' => 'seo'],
            'shots' => ['data' => ['/media/a.jpg', '/media/b.jpg']],
        ]);

        $ru = $page->extraData('faq', 'ru');
        self::assertSame('Заголовок ru', $ru['title']);
        self::assertSame('Вопрос 1', $ru['items'][0]['question']);
        self::assertSame('<p>Так</p>', $ru['items'][0]['answer'], 'ru → uk, якщо ru порожнє');
        self::assertSame(['a', 'b'], array_column($ru['items'][0]['tags'], 'name'));
        self::assertSame('Питання 2', $ru['items'][1]['question']);
        self::assertSame('Питання 1', $page->extraData('faq', 'uk')['items'][0]['question']);
        self::assertArrayNotHasKey('title', (array) $page->extraData('faq', 'en'), 'en без фолбеку на uk');
        self::assertSame('seo', $page->extraData('kind', 'en'), 'select мовонезалежний');
        self::assertSame(['/media/a.jpg', '/media/b.jpg'], $page->extraData('shots', 'ru'));
        self::assertNull($page->extraData('missing', 'uk'));
        self::assertNull($page->extraValue('faq', 'uk'), 'extraValue лише для текстових полів');
    }

    public function testDisplayCoversAllTypes(): void
    {
        $f = new CustomFields(self::config());
        $page = (new ServicePage())->setExtra([
            'kind' => ['data' => 'smm'],
            'note' => ['uk' => 'Текст'],
            'cta' => ['data' => ['url' => ['data' => '/kontakty/'], 'title' => ['uk' => 'Зв\'язатись', 'ru' => 'Связаться'], 'target' => ['data' => '_blank']]],
        ]);
        $rows = array_column($f->display($page, 'ru'), null, 'key');
        self::assertSame('SMM', $rows['kind']['value']);
        self::assertSame('smm', $rows['kind']['raw']);
        self::assertSame('Текст', $rows['note']['value']);
        self::assertSame(['url' => '/kontakty/', 'title' => 'Связаться', 'target' => '_blank'], $rows['cta']['data']);
        self::assertSame('', $rows['cta']['value']);
        self::assertSame('link', $rows['cta']['type']);
        self::assertArrayNotHasKey('faq', $rows);
        self::assertSame(['url' => '/kontakty/', 'title' => 'Зв\'язатись', 'target' => '_blank'], $f->valueOf($page, 'cta', 'uk'));
    }

    public function testSeedNodeBuildsNestedValues(): void
    {
        $f = new CustomFields(self::config());
        $node = $f->seedNode($this->def('faq'), [
            'title' => 'Часті питання',
            'image' => '/media/service_extra/faq.jpg',
            'items' => [
                ['question' => ['uk' => 'Як?', 'ru' => 'Как?'], 'answer' => '<p>Просто</p>', 'tags' => [['name' => 'a'], ['name' => 'b']]],
                ['question' => 'Де?'],
            ],
        ], ['uk', 'en']);

        self::assertSame('Часті питання', $node['data']['title']['uk']);
        self::assertSame('Часті питання', $node['data']['title']['en']);
        self::assertSame(['data' => '/media/service_extra/faq.jpg'], $node['data']['image']);
        $items = $node['data']['items']['data'];
        self::assertCount(2, $items);
        self::assertSame(['uk' => 'Як?', 'ru' => 'Как?'], $items[0]['question']);
        self::assertSame(['uk' => 'a'], $items[0]['tags']['data'][0]['name'] === ['uk' => 'a', 'en' => 'a'] ? ['uk' => 'a'] : []);
        self::assertSame(['uk' => 'Де?', 'en' => 'Де?'], $items[1]['question']);
        // однаковий результат після чистки (порожнього нема)
        self::assertSame($node, ExtraTree::clean($node));
    }

    public function testSeedNodeRejectsUnknownSubfieldAndWrongShape(): void
    {
        $f = new CustomFields(self::config());
        try {
            $f->seedNode($this->def('faq'), ['nope' => 'x'], ['uk']);
            self::fail('unknown subfield');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('nope', $e->getMessage());
        }
        $this->expectException(\RuntimeException::class);
        $f->seedNode($this->def('faq'), ['items' => ['question' => 'x']], ['uk']);
    }
}

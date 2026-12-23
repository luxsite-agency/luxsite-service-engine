<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Form\ExtraBlockType;
use App\Form\ExtraFieldsType;
use App\Form\ExtraMediaType;
use App\Form\ExtraNodeType;
use App\Form\ExtraRowType;
use App\ServiceSite\CustomFields;
use App\ServiceSite\ExtraMediaStorage;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationExtension;
use Symfony\Component\Form\PreloadedExtension;
use Symfony\Component\Form\Test\TypeTestCase;

/** Форма blocks: збереження лише полів обраного типу, службові ключі рядка, мовні значення. */
#[AllowMockObjectsWithoutExpectations]
final class ExtraBlocksFormTest extends TypeTestCase
{
    protected function getExtensions(): array
    {
        $fields = new CustomFields(['page' => [
            ['key' => 'layout', 'type' => 'blocks', 'shared' => ['page' => 'shared'], 'types' => [
                ['key' => 'hero', 'label' => ['uk' => 'Герой'], 'fields' => [
                    ['key' => 'title', 'type' => 'text', 'localized' => true],
                    ['key' => 'pic', 'type' => 'select', 'localized' => true, 'options' => ['a' => 'A', 'b' => 'B']],
                ]],
                ['key' => 'faq', 'fields' => [['key' => 'q', 'type' => 'text']]],
            ]],
        ]]);

        return [new HttpFoundationExtension(), new PreloadedExtension([
            new ExtraFieldsType($fields, ['uk', 'ru']),
            new ExtraNodeType(),
            new ExtraRowType(),
            new ExtraBlockType(),
            new ExtraMediaType(new ExtraMediaStorage(sys_get_temp_dir())),
        ], [])];
    }

    public function testRowKeepsOnlySelectedTypeFieldsAndMeta(): void
    {
        $stored = ['layout' => ['data' => [
            ['type' => ['data' => 'hero'], 'name' => ['data' => 'Г'], 'fields' => ['data' => ['title' => ['uk' => 'Привіт'], 'pic' => ['data' => ['uk' => ['data' => 'a']]]]]],
        ]]];
        $form = $this->factory->create(ExtraFieldsType::class, $stored, ['record_type' => 'page']);
        $row = $form->get('layout')->get('data')->get('0');
        self::assertSame('Привіт', $row->get('f_hero')->get('data')->get('title')->get('uk')->getData());
        self::assertSame('a', $row->get('f_hero')->get('data')->get('pic')->get('data')->get('uk')->get('data')->getData());
        self::assertSame('{"field":"type","equals":["hero"]}', $row->get('f_hero')->getConfig()->getOption('row_attr')['data-show-if']);
        // поля інших типів рядок не будує (інакше редагування запису з десятками блоків не вміщається в запит),
        // усі разом є лише в прототипі, звідки їх бере JS при зміні типу
        self::assertFalse($row->has('f_faq'));
        $prototype = $form->createView()['layout']['data']->vars['prototype'];
        self::assertArrayHasKey('f_faq', $prototype->children);
        self::assertArrayHasKey('f_hero', $prototype->children);

        $form->submit(['layout' => ['data' => [
            ['type' => ['data' => 'faq'], 'disabled' => ['data' => '1'], 'langs' => ['data' => ['uk']], 'name' => ['data' => ''], 'shared' => ['data' => ''],
                'f_hero' => ['data' => ['title' => ['uk' => 'Лишнє', 'ru' => ''], 'pic' => ['data' => ['uk' => ['data' => 'b'], 'ru' => ['data' => '']]]]],
                'f_faq' => ['data' => ['q' => ['uk' => 'Питання']]]],
            ['type' => ['data' => ''], 'shared' => ['data' => 'Спільний']],
        ]]]);
        self::assertTrue($form->isSynchronized());
        self::assertSame(['layout' => ['data' => [
            ['type' => ['data' => 'faq'], 'disabled' => ['data' => '1'], 'langs' => ['data' => ['uk']], 'fields' => ['data' => ['q' => ['uk' => 'Питання']]]],
            ['shared' => ['data' => 'Спільний']],
        ]]], $form->getData());
    }

    public function testReorderKeepsHiddenDataWithItsBlock(): void
    {
        // у кожного блока — те, чого у формі нема: мова поза app.locales і прибране з паку підполе
        $row = static fn (string $t): array => ['type' => ['data' => 'faq'], 'fields' => ['data' => ['q' => ['uk' => $t, 'en' => 'en-' . $t], 'gone' => ['data' => 'gone-' . $t]]]];
        $form = $this->factory->create(ExtraFieldsType::class, ['layout' => ['data' => [$row('A'), $row('B'), $row('C')]]], ['record_type' => 'page']);
        $sent = static fn (string $t): array => ['type' => ['data' => 'faq'], 'f_faq' => ['data' => ['q' => ['uk' => $t]]]];
        // браузер надсилає блоки в новому порядку, імена (індекси) лишаються свої; B видалено
        $form->submit(['layout' => ['data' => [2 => $sent('C'), 0 => $sent('A'), 3 => $sent('new')]]]);

        self::assertSame([$row('C'), $row('A'), ['type' => ['data' => 'faq'], 'fields' => ['data' => ['q' => ['uk' => 'new']]]]], $form->getData()['layout']['data']);
        $view = $form->createView();
        self::assertSame(['2', '0', '3'], array_map('strval', array_keys($view['layout']['data']->children)), 'повторний показ форми — у тому ж порядку');
    }

    public function testUnknownTypeAndMissingSharedBlockSurviveSave(): void
    {
        $unknown = ['type' => ['data' => 'old_type'], 'fields' => ['data' => ['x' => ['uk' => 'Дані']]]];
        $form = $this->factory->create(ExtraNodeType::class, null, [
            'def' => (new CustomFields(['page' => [['key' => 'layout', 'type' => 'blocks', 'shared' => ['page' => 's'], 'types' => [['key' => 'a', 'fields' => [['key' => 'x']]]]]]]))->definition('page', 'layout'),
            'shared_names' => ['Є'],
        ]);
        $form->setData(['data' => [$unknown, ['shared' => ['data' => 'Перейменований']]]]);
        // відправляємо те, що браузер узяв би з форми без змін
        $value = static function (\Symfony\Component\Form\FormView $v) use (&$value): mixed {
            if ($v->children === []) {
                return isset($v->vars['checked']) ? ($v->vars['checked'] ? $v->vars['value'] : null) : $v->vars['value'];
            }
            $out = [];
            foreach ($v->children as $k => $c) {
                $x = $value($c);
                if ($x !== null) {
                    $out[$k] = $x;
                }
            }

            return $out;
        };
        $form->submit($value($form->createView()));

        self::assertTrue($form->isSynchronized() && $form->isValid(), (string) $form->getErrors(true));
        $rows = \App\ServiceSite\ExtraTree::clean($form->getData())['data'];
        self::assertSame($unknown, $rows[0]);
        self::assertSame(['shared' => ['data' => 'Перейменований']], $rows[1]);
    }

    public function testRecordsKeepSubmittedOrder(): void
    {
        $choices = ['Анна' => '1', 'Борис' => '2', 'Віктор' => '3'];
        $form = $this->factory->create(\App\Form\ExtraRecordsType::class, ['3', '1'], ['of' => 'member', 'choices' => $choices]);
        self::assertSame(['3', '1', '2'], array_values(array_map(static fn ($c): string => $c->value, $form->createView()->vars['choices'])), 'обрані — першими, у збереженому порядку');
        $form->submit(['2', '3', '1']);
        self::assertSame(['2', '3', '1'], $form->getData());
    }

    public function testOldSingleValueGoesToEveryLanguageWhenLocalizedIsTurnedOn(): void
    {
        $def = (new CustomFields(['page' => [['key' => 'doc', 'type' => 'url', 'localized' => true]]]))->definition('page', 'doc');
        $form = $this->factory->create(ExtraNodeType::class, ['data' => '/a.pdf'], ['def' => $def, 'locales' => ['uk', 'ru', 'en']]);
        $form->submit(['data' => ['uk' => ['data' => '/a.pdf'], 'ru' => ['data' => ''], 'en' => ['data' => '/a.pdf']]]);
        self::assertSame(['data' => ['uk' => ['data' => '/a.pdf'], 'en' => ['data' => '/a.pdf']]], \App\ServiceSite\ExtraTree::clean($form->getData()));
        self::assertSame('/a.pdf', $form->createView()['data']['en']['data']->vars['value']);
    }

    public function testSharedChoiceIsSelectWhenNamesGiven(): void
    {
        $form = $this->factory->create(ExtraFieldsType::class, ['layout' => ['data' => [['shared' => ['data' => 'Сертифікати 1']]]]], ['record_type' => 'page']);
        // без названих блоків — вільний текст (стара поведінка)
        self::assertSame('Сертифікати 1', $form->get('layout')->get('data')->get('0')->get('shared')->get('data')->getData());
        $node = $this->factory->create(ExtraNodeType::class, null, [
            'def' => (new CustomFields(['page' => [['key' => 'layout', 'type' => 'blocks', 'shared' => ['page' => 's'], 'types' => [['key' => 'a', 'fields' => [['key' => 'x']]]]]]]))->definition('page', 'layout'),
            'shared_names' => ['Сертифікати 1', 'Сертифікати 2'],
            'shared_usage' => ['Сертифікати 1' => 3],
        ]);
        $node->setData(['data' => [[]]]);
        $choice = $node->get('data')->get('0')->get('shared')->get('data');
        self::assertInstanceOf(\Symfony\Component\Form\Extension\Core\Type\ChoiceType::class, $choice->getConfig()->getType()->getInnerType());
        self::assertSame(['Сертифікати 1 (використано: 3)' => 'Сертифікати 1', 'Сертифікати 2 (використано: 0)' => 'Сертифікати 2'], $choice->getConfig()->getOption('choices'), 'у списку видно, скільки записів використовують блок');
        $row = $node->get('data')->get('0');
        self::assertTrue($row->has('make_shared') && $row->has('make_own'), 'кнопки-прапорці «Зробити глобальним» і «Зробити власну копію»');
        self::assertSame(['field' => 'shared', 'empty' => true], json_decode($row->get('make_shared')->getConfig()->getOption('row_attr')['data-show-if'], true));
        self::assertSame(['Сертифікати 1' => 3], json_decode($row->get('name')->getConfig()->getOption('row_attr')['data-usage'], true));

        $onShared = $this->factory->create(ExtraNodeType::class, null, ['def' => $node->getConfig()->getOption('def'), 'is_shared_page' => true]);
        $onShared->setData(['data' => [[]]]);
        self::assertFalse($onShared->get('data')->get('0')->has('make_shared'), 'на самій службовій сторінці дій «зробити глобальним» нема');
    }
}

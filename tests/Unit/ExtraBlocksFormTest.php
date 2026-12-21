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
        self::assertSame('{"field":"type","equals":["faq"]}', $row->get('f_faq')->getConfig()->getOption('row_attr')['data-show-if']);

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

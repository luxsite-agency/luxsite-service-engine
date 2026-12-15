<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\ServicePage;
use App\Entity\ServicePost;
use App\ServiceSite\Relations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Опис зв'язків паку (app.relations): розбір, значення за замовчуванням, зворотні ключі, відмова на хибний конфіг. */
final class RelationsConfigTest extends TestCase
{
    public function testDefaultsAndLookup(): void
    {
        $r = new Relations(['post_cats' => [
            'from' => 'post', 'to' => 'category', 'primary' => true, 'label' => ['uk' => 'Рубрики'],
            'reverse' => ['key' => 'cat_posts', 'label' => ['uk' => 'Статті рубрики']],
        ]]);

        $def = $r->get('post_cats');
        self::assertNotNull($def);
        self::assertTrue($def['multiple'], 'multiple за замовчуванням true');
        self::assertTrue($def['ordered'], 'primary потребує порядку');
        self::assertSame('Рубрики', $def['label']['uk']);
        self::assertSame('Рубрики', $def['label']['ru'], 'ru без перекладу = uk');
        self::assertSame(['key' => 'post_cats', 'reverse' => false], ['key' => $r->resolve('post_cats')['def']['key'], 'reverse' => $r->resolve('post_cats')['reverse']]);
        self::assertTrue($r->resolve('cat_posts')['reverse']);
        self::assertSame('post_cats', $r->resolve('cat_posts')['def']['key']);
        self::assertNull($r->resolve('nope'));
        self::assertSame(['post_cats'], array_column($r->forward('post'), 'key'));
        self::assertSame(['post_cats'], array_column($r->reverse('category'), 'key'));
        self::assertSame([], $r->forward('page'));
        self::assertFalse($r->isEmpty());
        self::assertTrue((new Relations([]))->isEmpty());
    }

    public function testFromParentLimitsPages(): void
    {
        $r = new Relations(['case_items' => ['from' => 'page', 'from_parent' => 'cases', 'to' => 'item']]);

        self::assertSame(['case_items'], array_column($r->forward('page', 'cases'), 'key'));
        self::assertSame([], $r->forward('page', 'team'));
        self::assertSame([], $r->forward('page', null));
    }

    public function testParentsAcceptStringOrList(): void
    {
        $r = new Relations(['a' => ['from' => 'post', 'to' => 'page', 'to_parent' => ['team', 'staff']], 'b' => ['from' => 'post', 'to' => 'page', 'to_parent' => 'team']]);

        self::assertSame(['team', 'staff'], $r->get('a')['to_parent']);
        self::assertSame(['team'], $r->get('b')['to_parent']);
        self::assertSame([], (new Relations(['c' => ['from' => 'post', 'to' => 'page']]))->get('c')['to_parent']);
        $this->expectException(\InvalidArgumentException::class);
        new Relations(['d' => ['from' => 'post', 'to' => 'page', 'to_parent' => [['x']]]]);
    }

    public function testDistrictCityFilter(): void
    {
        $r = new Relations(['case_districts' => ['from' => 'page', 'to' => 'district', 'to_city' => ['kyiv']]]);

        self::assertSame(['kyiv'], $r->get('case_districts')['to_city']);
    }

    public function testTypeOf(): void
    {
        self::assertSame('post', Relations::typeOf(new ServicePost()));
        self::assertSame('page', Relations::typeOf(new ServicePage()));
        self::assertNull(Relations::typeOf(new \stdClass()));
    }

    /** @param array<string, mixed> $config */
    #[DataProvider('badConfigs')]
    public function testRejectsBadConfig(array $config, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote($message, '/') . '/u');
        new Relations($config);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function badConfigs(): iterable
    {
        yield 'ключ з великими літерами' => [['Bad-Key' => ['from' => 'post', 'to' => 'item']], 'ключ'];
        yield 'невідомий from' => [['k' => ['from' => 'order', 'to' => 'item']], 'k.from'];
        yield 'невідомий to' => [['k' => ['from' => 'post', 'to' => '']], 'k.to'];
        yield 'to_parent не для сторінок' => [['k' => ['from' => 'post', 'to' => 'item', 'to_parent' => 'team']], 'to_parent'];
        yield 'from_parent не для сторінок' => [['k' => ['from' => 'post', 'to' => 'item', 'from_parent' => 'cases']], 'from_parent'];
        yield 'to_category не для послуг' => [['k' => ['from' => 'post', 'to' => 'page', 'to_category' => ['a']]], 'to_category'];
        yield 'хибний to_city' => [['k' => ['from' => 'page', 'to' => 'district', 'to_city' => 'Kyiv!']], 'k.to_city'];
        yield 'to_city не для районів' => [['k' => ['from' => 'page', 'to' => 'item', 'to_city' => ['kyiv']]], 'k.to_city'];
        yield 'primary без multiple' => [['k' => ['from' => 'post', 'to' => 'category', 'primary' => true, 'multiple' => false]], 'primary'];
        yield 'хибний reverse.key' => [['k' => ['from' => 'post', 'to' => 'item', 'reverse' => ['key' => 'Bad']]], 'reverse.key'];
        yield 'reverse.key збігається з ключем' => [[
            'a' => ['from' => 'post', 'to' => 'item'],
            'b' => ['from' => 'page', 'to' => 'item', 'reverse' => ['key' => 'a']],
        ], 'reverse.key'];
        yield 'два однакові reverse.key' => [[
            'a' => ['from' => 'post', 'to' => 'item', 'reverse' => ['key' => 'r']],
            'b' => ['from' => 'page', 'to' => 'item', 'reverse' => ['key' => 'r']],
        ], 'reverse.key'];
    }
}

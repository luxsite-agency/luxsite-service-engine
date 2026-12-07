<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\ServiceSite\SitemapSections;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SitemapSectionsConfigTest extends TestCase
{
    /** @param array<mixed> $sections @param list<string> $locales */
    #[DataProvider('bad')]
    public function testBadConfigFailsAtStart(array $sections, array $locales, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        SitemapSections::validated($sections, $locales);
    }

    public static function bad(): iterable
    {
        yield 'дві мови' => [['a-map' => []], ['en', 'ru'], 'однією мовою'];
        yield 'ім’я' => [['EN' => []], ['en'], '«EN»'];
        yield 'два розділи «решта»' => [['one' => [], 'two' => []], ['en'], 'лише один'];
        yield 'невідомий ключ' => [['one' => ['prefix' => 'x']], ['en'], 'prefix'];
        yield 'батько двічі' => [['one' => ['under' => ['x']], 'two' => ['under' => ['x']]], ['en'], '«x»'];
        yield 'ключ поля' => [['one' => ['image' => 'a"b']], ['en'], 'image'];
    }

    public function testOffByDefaultAndGoodConfig(): void
    {
        self::assertSame([], SitemapSections::validated([], ['uk', 'ru']));
        self::assertSame(['goods' => ['under' => ['goods'], 'image' => null, 'caption' => null]], SitemapSections::validated(['goods' => ['under' => 'goods']], ['en']));
    }
}

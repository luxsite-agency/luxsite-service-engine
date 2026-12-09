<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\ServiceSite\PageSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** app.page_schema: порожній — вимкнено (сайти без нього не змінюються); хибна форма — помилка на старті, не мовчазний пропуск */
final class PageSchemaConfigTest extends TestCase
{
    public function testEmptyConfigDisables(): void
    {
        self::assertFalse((new PageSchema([]))->enabled());
        self::assertTrue((new PageSchema(['nodes' => []]))->enabled());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalid(): iterable
    {
        yield 'невідомий ключ' => [['nodez' => []]];
        yield 'locales не список' => [['locales' => 'en']];
        yield 'nodes не список мап' => [['nodes' => ['x']]];
        yield 'вузол без @type' => [['nodes' => [['name' => 'x']]]];
        yield 'fields не рядки' => [['fields' => ['datePublished' => ['x']]]];
        yield 'старий ключ dates' => [['dates' => ['datePublished' => 'published']]];
        yield 'крихта без url' => [['crumbs_after_home' => [['name' => ['en' => 'x']]]]];
        yield 'pages не мапа списків' => [['pages' => ['calc' => ['@type' => 'X']]]];
    }

    /** @param array<string, mixed> $config */
    #[DataProvider('invalid')]
    public function testInvalidConfigThrows(array $config): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PageSchema($config);
    }

    public function testFaqFromDetails(): void
    {
        $html = '<details><summary>Q <i>one</i>?</summary><p>A&nbsp;one &mdash; <a href="/x/">link</a>.</p></details>'
            . '<details><summary></summary><p>no question</p></details><details><summary>Q2</summary></details>';
        self::assertSame([['Q one?', 'A one — link.']], PageSchema::faqFromHtml($html), 'порожні питання чи відповіді пропускаються');
        self::assertSame([], PageSchema::faqFromHtml(null));
    }
}

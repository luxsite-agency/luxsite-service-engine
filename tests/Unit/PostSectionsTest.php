<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\ServicePost;
use App\ServiceSite\PostSections;
use PHPUnit\Framework\TestCase;

final class PostSectionsTest extends TestCase
{
    public function testWithoutSectionsOneSectionFromBlogPrefix(): void
    {
        $s = new PostSections([], null, 'articles');
        self::assertFalse($s->enabled());
        self::assertSame('articles', $s->defaultPrefix());
        self::assertSame('articles', $s->requirement());
        self::assertSame(['articles'], $s->prefixes());
        self::assertSame('articles', $s->prefixOf((new ServicePost())->setSection('blog')), 'розділ статті ігнорується');
        self::assertNull($s->keyOf(new ServicePost()));
    }

    public function testSections(): void
    {
        $s = new PostSections(['news' => ['prefix' => 'news'], 'blog' => ['prefix' => 'blog-ua']], null, 'blog');
        self::assertTrue($s->enabled());
        self::assertSame('news', $s->defaultKey(), 'типовий — перший ключ');
        self::assertSame('news|blog\-ua', $s->requirement());
        self::assertSame('blog', $s->keyForPrefix('blog-ua'));
        self::assertNull($s->keyForPrefix('blog'));
        self::assertSame('blog-ua', $s->prefixOf((new ServicePost())->setSection('blog')));
        self::assertSame('news', $s->prefixOf(new ServicePost()), 'без розділу — типовий');
        self::assertSame('news', $s->prefixOf((new ServicePost())->setSection('gone')), 'розділ, якого вже нема в паку, — типовий');
        self::assertTrue($s->isKnown('blog'));
        self::assertFalse($s->isKnown('nope'));
        self::assertSame('blog', (new PostSections(['news' => ['prefix' => 'news'], 'blog' => ['prefix' => 'blog']], 'blog', 'blog'))->defaultKey());
    }

    /** @return iterable<string, array{array<string, mixed>, ?string}> */
    public static function invalid(): iterable
    {
        yield 'ключ з великої' => [['News' => ['prefix' => 'news']], null];
        yield 'довгий ключ' => [[str_repeat('a', 33) => ['prefix' => 'news']], null];
        yield 'однакові префікси' => [['news' => ['prefix' => 'news'], 'blog' => ['prefix' => 'news']], null];
        yield 'зарезервований' => [['news' => ['prefix' => 'services']], null];
        yield 'мова' => [['news' => ['prefix' => 'ru']], null];
        yield 'префікс не сегмент' => [['news' => ['prefix' => 'a/b']], null];
        yield 'невідомий типовий' => [['news' => ['prefix' => 'news']], 'blog'];
    }

    /** @param array<string, mixed> $sections */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid')]
    public function testInvalidConfigFails(array $sections, ?string $default): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PostSections::validate($sections, $default, ['uk', 'ru'], ['calculator']);
    }
}

<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\ServiceSite\Sources\SourceOf;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Джерело переходу — як sourceOf воркера, з якого сайт переїхав */
final class SourceOfTest extends TestCase
{
    private const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    /** @return iterable<string, array{string, string, string, array{kind: string, source: string}|null}> */
    public static function cases(): iterable
    {
        yield 'AI читає сторінку' => ['Mozilla/5.0 AppleWebKit/537.36; compatible; ChatGPT-User/1.0; +https://openai.com/bot', '', '', ['kind' => 'fetch', 'source' => 'ChatGPT']];
        yield 'AI-пошук (бот, але рахується)' => ['Mozilla/5.0 (compatible; OAI-SearchBot/1.0)', '', '', ['kind' => 'fetch', 'source' => 'ChatGPT search']];
        yield 'пошуковий бот' => ['Mozilla/5.0 (compatible; Googlebot/2.1)', 'https://www.google.com/', '', null];
        yield 'порожній UA' => ['', 'https://www.google.com/', '', null];
        yield 'utm_source AI' => [self::BROWSER, '', 'chatgpt.com', ['kind' => 'ref', 'source' => 'ChatGPT']];
        yield 'utm_source з www і регістром' => [self::BROWSER, '', 'WWW.Perplexity.AI', ['kind' => 'ref', 'source' => 'Perplexity']];
        yield 'реферер AI' => [self::BROWSER, 'https://claude.ai/chat/x', '', ['kind' => 'ref', 'source' => 'Claude']];
        yield 'Google будь-якої країни' => [self::BROWSER, 'https://www.google.co.uk/', '', ['kind' => 'ref', 'source' => 'Google']];
        yield 'Gemini — не Google' => [self::BROWSER, 'https://gemini.google.com/app', '', ['kind' => 'ref', 'source' => 'Gemini']];
        yield 'Bing' => [self::BROWSER, 'https://www.bing.com/search?q=x', '', ['kind' => 'ref', 'source' => 'Bing']];
        yield 'DuckDuckGo' => [self::BROWSER, 'https://duckduckgo.com/', '', ['kind' => 'ref', 'source' => 'Other search']];
        yield 'інший сайт' => [self::BROWSER, 'https://forum.example/t/1', '', ['kind' => 'ref', 'source' => 'Other sites']];
        yield 'прямий захід' => [self::BROWSER, '', '', null];
        yield 'внутрішній перехід' => [self::BROWSER, 'https://www.site.example/benefits/', '', null];
        yield 'свій реферер з utm' => [self::BROWSER, 'https://site.example/', 'Newsletter', ['kind' => 'ref', 'source' => 'utm:newsletter']];
    }

    /** @param array{kind: string, source: string}|null $expected */
    #[DataProvider('cases')]
    public function testClassify(string $ua, string $referer, string $utm, ?array $expected): void
    {
        self::assertSame($expected, SourceOf::classify($ua, $referer, $utm, 'site.example'));
    }
}

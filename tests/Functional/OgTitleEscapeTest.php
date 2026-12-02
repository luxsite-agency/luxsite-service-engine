<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceItem;

/**
 * og:title екранується один раз, як <title>: апостроф і & у заголовку сторінки не стають «&amp;#039;» у прев'ю соцмереж
 * (|striptags знімав з block('title') позначку «безпечно», і вже екранований текст екранувався вдруге).
 */
final class OgTitleEscapeTest extends SeoTestCase
{
    public function testOgTitleEscapedOnce(): void
    {
        $this->em()->find(ServiceItem::class, $this->itemId)->setMetaTitleUk("Пральні машини: м'яко & \"швидко\" <b>");
        $this->em()->flush();
        $html = (string) $this->http('GET', 'https://' . $this->apex . '/services/item-' . $this->s . '/')->getContent();
        self::assertMatchesRegularExpression('~<meta property="og:title" content="([^"]*)">~', $html);
        preg_match('~<meta property="og:title" content="([^"]*)">~', $html, $og);
        preg_match('~<title>(.*?)</title>~s', $html, $title);
        self::assertStringNotContainsString('&amp;#039;', $og[1]);
        self::assertStringNotContainsString('&amp;amp;', $og[1]);
        self::assertSame(html_entity_decode(trim($title[1]), \ENT_QUOTES | \ENT_HTML5), html_entity_decode($og[1], \ENT_QUOTES | \ENT_HTML5), 'og:title = <title> після розкодування');
        self::assertStringContainsString("м'яко & \"швидко\"", html_entity_decode($og[1], \ENT_QUOTES | \ENT_HTML5));
    }
}

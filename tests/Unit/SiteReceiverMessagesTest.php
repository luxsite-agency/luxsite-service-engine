<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\ServiceSite\Receiver\SiteReceiverMessages as M;
use PHPUnit\Framework\TestCase;

/** Тексти повідомлень у Telegram — побайтно як у воркера, з якого переїжджає сайт (buildMsg, buildHot, intentOf, inAppOf, isBotVisit) */
final class SiteReceiverMessagesTest extends TestCase
{
    public function testVisitReportWithReferrerInAppAndRepeatedPages(): void
    {
        $pages = ['/', '/benefits/', '/claim-denied/', '/benefits/', '/for-employers/', '/how-to-file/'];
        $text = M::visit(['p' => $pages, 'lang' => 'es', 'dur' => '89', 'r' => 'google.com'], 'Queens, New York, US', M::device('iPhone'), 'Instagram app');

        self::assertSame(
            "\u{1F7E2} New visit — Queens, New York, US · \u{1F1EA}\u{1F1F8} ES · \u{1F4F1} Mobile\n"
            . "Intent: Claim problem (denial / appeal / settlement) · Researching benefit amounts · Employer — compliance / cost\n"
            . "6 views / 5 pages · ~1m · from google.com · in-app: Instagram app\n\n"
            . " • /\n • /benefits/\n • /claim-denied/\n • /for-employers/\n • /how-to-file/",
            $text,
        );
    }

    public function testVisitLimitsPagesAndDefaults(): void
    {
        $pages = array_map(static fn (int $i): string => '/p' . $i . '/', range(1, 35));
        $text = M::visit(['p' => $pages, 'dur' => 'x', 'r' => str_repeat('a', 70)], '', '', '');

        self::assertStringStartsWith("\u{1F7E2} New visit — Unknown location · \u{1F1FA}\u{1F1F8} EN · \nIntent: General research\n30 views / 30 pages · ~1m · from " . str_repeat('a', 60) . "\n\n", $text);
        self::assertSame(12, substr_count($text, ' • '), 'у списку до 12 сторінок');
    }

    public function testHotEvents(): void
    {
        self::assertSame(
            "\u{1F534}\u{1F4DD} CONSULTATION FORM SUBMITTED\nUnknown location · \u{1F1FA}\u{1F1F8} EN · \u{1F4BB} Desktop\nFrom: /consultation/\n(no fields captured)",
            M::hot(['event' => 'form', 'p' => ['/consultation/']], '', M::device('Mozilla/5.0 (X11; Linux x86_64)')),
        );
        self::assertSame(
            "\u{1F534}\u{1F4DD} CONSULTATION FORM SUBMITTED\nAlbany, US · \u{1F1F7}\u{1F1FA} RU · \u{1F4BB} Desktop\nFrom: /ru/consultation/\n• Injury date: 2026-11-02\n• Came from: ext:google.com\n• custom_key: " . str_repeat('я', 400),
            M::hot(['event' => 'form', 'p' => ['/ru/consultation/'], 'lang' => 'ru', 'fields' => [
                'date_of_injury' => '2026-11-02', 'topic' => '', 'source_page' => 'ext:google.com', 'custom_key' => str_repeat('я', 450),
            ]], 'Albany, US', M::device('')),
        );
        self::assertSame("\u{1F534} Lead event (whatsapp)\nUnknown location · \u{1F1FA}\u{1F1F8} EN · \u{1F4BB} Desktop", M::hot(['event' => 'whatsapp', 'p' => []], '', M::device('')));
    }

    public function testInAppBrowsers(): void
    {
        self::assertSame('Facebook app', M::inApp('Mozilla/5.0 (iPhone) [FBAN/FBIOS;FBAV/450.0]'));
        self::assertSame('Messenger app', M::inApp('Mozilla/5.0 [FBAN/Messenger]'));
        self::assertSame("an Android app's built-in browser", M::inApp('Mozilla/5.0 (Linux; Android 14; wv) AppleWebKit/537.36'));
        self::assertSame("an iPhone app's built-in browser", M::inApp('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148'));
        self::assertSame('', M::inApp('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1'));
    }

    public function testBots(): void
    {
        self::assertTrue(M::isBot('', '', ''));
        self::assertTrue(M::isBot('Mozilla/5.0 (compatible; Googlebot/2.1)', '', ''));
        self::assertTrue(M::isBot('Mozilla/5.0 HeadlessChrome/131.0', '', ''));
        self::assertTrue(M::isBot('Mozilla/5.0 (Windows NT 10.0)', 'Council Bluffs', 'Iowa'), 'місто дата-центру');
        self::assertFalse(M::isBot('Mozilla/5.0 (Windows NT 10.0)', 'Council Bluffs', 'Nebraska'));
        self::assertFalse(M::isBot('Mozilla/5.0 (Windows NT 10.0)', 'Brooklyn', 'New York'));
    }
}

<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite\Receiver;

/**
 * Тексти повідомлень приймача (app.site_receiver) у Telegram. Порт функцій воркера, з якого сайт переїжджає на рушій
 * (buildMsg, buildHot, intentOf, inAppOf, isBotVisit): власник чату звик до цих текстів, тож формат не змінюємо.
 * Звичайний текст без parse_mode — розмітка в даних відвідувача не спрацює.
 */
final class SiteReceiverMessages
{
    /** Підписи полів форми; невідомий ключ іде як є */
    private const LABELS = [
        'name' => 'Name',
        'phone_or_email' => 'Phone/Email',
        'phone' => 'Phone',
        'email' => 'Email',
        'preferred_contact' => 'Prefers',
        'date_of_injury' => 'Injury date',
        'claim_status' => 'Claim status',
        'topic' => 'Topic',
        'message' => 'Message',
        'source_page' => 'Came from',
    ];

    /** Наміри за адресами відвіданих сторінок (до трьох) */
    private const INTENTS = [
        '#/(consultation|attorney)\b#' => "\u{1F525} Looking for a lawyer",
        '#/(claim-denied|appeals-and-hearings|section-32|uninsured-employer)#' => 'Claim problem (denial / appeal / settlement)',
        '#/(benefit-calculator|benefit-rates|benefits|schedule-loss|settlement-calculator|average-weekly-wage|payment-schedule)#' => 'Researching benefit amounts',
        '#/(for-employers|coverage-requirements|cost-of-workers-comp|no-coverage-penalties)#' => "Employer \u{2014} compliance / cost",
        '#/how-to-file#' => 'Wants to file a claim',
        '#/(can-you-be-fired|independent-contractor|undocumented-workers)#' => 'Worried about their rights / status',
    ];

    private const BOT_UA = '/bot|crawl|spider|slurp|headless|lighthouse|pagespeed|preview|python|curl|wget|httpclient|monitor|phantom|selenium|puppeteer|playwright/i';

    /** Міста дата-центрів (місто + регіон): візити звідти — сканери хмар */
    private const DC_TOWNS = [
        ['Moses Lake', '/^(WA|Washington)$/i'],
        ['Quincy', '/^(WA|Washington)$/i'],
        ['Council Bluffs', '/^(IA|Iowa)$/i'],
        ['Boydton', '/^(VA|Virginia)$/i'],
        ['The Dalles', '/^(OR|Oregon)$/i'],
        ['Prineville', '/^(OR|Oregon)$/i'],
    ];

    /**
     * Звіт про візит (visit.js шле один раз, коли відвідувач іде з сайту).
     *
     * @param array<string, mixed> $b p — сторінки, lang, dur — секунди, r — домен-реферер
     */
    public static function visit(array $b, string $loc, string $dev, string $inApp): string
    {
        $pages = array_map(self::str(...), \array_slice(array_values(\is_array($b['p'] ?? null) ? $b['p'] : []), 0, 30));
        $uniq = array_values(array_unique($pages));
        $dur = is_numeric($b['dur'] ?? null) ? (float) $b['dur'] : 0.0;
        $mins = max(1, (int) round($dur / 60));
        $r = self::str($b['r'] ?? '');
        $from = ($r !== '' ? 'from ' . mb_substr($r, 0, 60) : 'source unknown (no referrer)') . ($inApp !== '' ? ' · in-app: ' . $inApp : '');
        $list = implode("\n", array_map(static fn (string $p): string => " \u{2022} " . $p, \array_slice($uniq, 0, 12)));

        return "\u{1F7E2} New visit \u{2014} " . ($loc !== '' ? $loc : 'Unknown location') . ' · ' . self::flag($b) . ' · ' . $dev
            . "\nIntent: " . self::intent(implode(' ', $pages))
            . "\n" . \count($pages) . ' views / ' . \count($uniq) . ' pages · ~' . $mins . 'm · ' . $from
            . "\n\n" . $list;
    }

    /**
     * Гаряча подія: event = call (натиснули дзвінок), form (надіслали форму; fields — її поля) або інша.
     *
     * @param array<string, mixed> $b
     * @param int $messageMax межа поля message (решта полів — 400); більша — коли Telegram лишився єдиним каналом заявки
     */
    public static function hot(array $b, string $loc, string $dev, int $messageMax = 400): string
    {
        $page = \is_array($b['p'] ?? null) && isset($b['p'][0]) ? self::str($b['p'][0]) : '';
        $where = ($loc !== '' ? $loc : 'Unknown location') . ' · ' . self::flag($b) . ' · ' . $dev;
        $event = self::str($b['event'] ?? '');
        if ($event === 'call') {
            return "\u{1F534}\u{1F4DE} CALL BUTTON TAPPED\n" . $where . "\nOn page: " . $page;
        }
        if ($event === 'form') {
            $lines = '';
            foreach (\is_array($b['fields'] ?? null) ? $b['fields'] : [] as $k => $raw) {
                // як у JS: порожнє, 0, false, null — пропускаємо; рядок "0" — ні
                $v = self::str($raw);
                if ($v !== '' && $raw !== 0 && $raw !== 0.0 && $raw !== false) {
                    $lines .= "\n\u{2022} " . (self::LABELS[$k] ?? (string) $k) . ': ' . mb_substr($v, 0, $k === 'message' ? $messageMax : 400);
                }
            }
            $header = str_contains($page, '/contact/') ? "\u{1F4DD} WEBSITE CONTACT FORM (site feedback)" : "\u{1F534}\u{1F4DD} CONSULTATION FORM SUBMITTED";

            return $header . "\n" . $where . "\nFrom: " . $page . ($lines !== '' ? $lines : "\n(no fields captured)");
        }

        return "\u{1F534} Lead event (" . mb_substr($event, 0, 40) . ")\n" . $where;
    }

    public static function device(string $ua): string
    {
        return preg_match('/Mobi|Android|iPhone|iPad|iPod|Tablet/i', $ua) === 1 ? "\u{1F4F1} Mobile" : "\u{1F4BB} Desktop";
    }

    /** Вбудований браузер застосунку (Instagram, Facebook…) — підказка, звідки прийшли без реферера */
    public static function inApp(string $ua): string
    {
        foreach ([
            '/Instagram/i' => 'Instagram app',
            '#FBAN/Messenger|MessengerForiOS|FB_IAB/Orca#i' => 'Messenger app',
            '/FBAN|FBAV|FB_IAB|FBIOS/i' => 'Facebook app',
            '#GSA/#' => 'Google app',
            '/LinkedInApp/i' => 'LinkedIn app',
            '/Snapchat/i' => 'Snapchat app',
            '/musical_ly|TikTok|BytedanceWebview/i' => 'TikTok app',
            '/Twitter/i' => 'X (Twitter) app',
            '/Pinterest/i' => 'Pinterest app',
            '#\bLine/#' => 'LINE app',
            '/BingSapphire|BingWeb/i' => 'Bing app',
            '#DuckDuckGo/#' => 'DuckDuckGo browser',
            '/; wv\)/' => "an Android app's built-in browser",
        ] as $rx => $label) {
            if (preg_match($rx, $ua) === 1) {
                return $label;
            }
        }
        if (preg_match('/(iPhone|iPad|iPod)/', $ua) === 1 && str_contains($ua, 'AppleWebKit') && !str_contains($ua, 'Safari/')) {
            return "an iPhone app's built-in browser";
        }

        return '';
    }

    /**
     * Бот: порожній чи службовий User-Agent або місто дата-центру. Фільтр воркера за ASN тут недоступний
     * (номера мережі в заголовках запиту нема) — лишаються UA і місто.
     */
    public static function isBot(string $ua, string $city, string $region): bool
    {
        if ($ua === '' || preg_match(self::BOT_UA, $ua) === 1) {
            return true;
        }
        foreach (self::DC_TOWNS as [$town, $rx]) {
            if ($town === $city && preg_match($rx, $region) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function intent(string $paths): string
    {
        $t = [];
        foreach (self::INTENTS as $rx => $label) {
            if (preg_match($rx, $paths) === 1) {
                $t[] = $label;
            }
        }

        return $t !== [] ? implode(' · ', \array_slice($t, 0, 3)) : 'General research';
    }

    /** @param array<string, mixed> $b */
    private static function flag(array $b): string
    {
        return match ($b['lang'] ?? null) {
            'ru' => "\u{1F1F7}\u{1F1FA} RU",
            'es' => "\u{1F1EA}\u{1F1F8} ES",
            default => "\u{1F1FA}\u{1F1F8} EN",
        };
    }

    private static function str(mixed $v): string
    {
        return \is_scalar($v) ? (string) $v : '';
    }
}

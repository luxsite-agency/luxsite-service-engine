<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite\Sources;

/**
 * Джерело переходу на сторінку (облік джерел, app.source_stats): AI-асистент, що читає сторінку за запитом людини
 * (kind fetch), або перехід з AI-чату, пошуку, іншого сайту чи з utm_source (kind ref). Прямий захід, внутрішній
 * перехід і боти — null. Порт функції sourceOf воркера, з якого сайт переїхав: назви джерел ті самі.
 */
final class SourceOf
{
    public const KIND_FETCH = 'fetch';
    public const KIND_REF = 'ref';

    private const AI_HOSTS = [
        'chatgpt.com' => 'ChatGPT',
        'chat.openai.com' => 'ChatGPT',
        'perplexity.ai' => 'Perplexity',
        'gemini.google.com' => 'Gemini',
        'copilot.microsoft.com' => 'Copilot',
        'claude.ai' => 'Claude',
        'chat.deepseek.com' => 'DeepSeek',
        'grok.com' => 'Grok',
        'meta.ai' => 'Meta AI',
        'you.com' => 'You.com',
        'chat.mistral.ai' => 'Mistral',
    ];

    /** Агенти AI-асистентів, що відкривають сторінку за запитом людини (UA містить рядок) */
    private const AI_FETCHERS = [
        'ChatGPT-User' => 'ChatGPT',
        'OAI-SearchBot' => 'ChatGPT search',
        'Perplexity-User' => 'Perplexity',
        'Claude-User' => 'Claude',
        'MistralAI-User' => 'Mistral',
        'DuckAssistBot' => 'DuckDuckGo AI',
    ];

    private const BOT_UA = '/bot|crawl|spider|slurp|headless|python|curl|wget|httpclient|preview|scan|monitor/i';

    /** @return array{kind: string, source: string}|null */
    public static function classify(string $userAgent, string $referer, string $utmSource, string $ownHost): ?array
    {
        foreach (self::AI_FETCHERS as $needle => $label) {
            if (str_contains($userAgent, $needle)) {
                return ['kind' => self::KIND_FETCH, 'source' => $label];
            }
        }
        if ($userAgent === '' || preg_match(self::BOT_UA, $userAgent) === 1) {
            return null;
        }
        $utm = self::bare($utmSource);
        if ($utm !== '' && isset(self::AI_HOSTS[$utm])) {
            return ['kind' => self::KIND_REF, 'source' => self::AI_HOSTS[$utm]];
        }
        $host = parse_url($referer, \PHP_URL_HOST);
        $rh = \is_string($host) ? self::bare($host) : '';
        if ($rh === '' || $rh === self::bare($ownHost)) {
            return $utm !== '' ? ['kind' => self::KIND_REF, 'source' => 'utm:' . mb_substr($utm, 0, 40)] : null;
        }

        return ['kind' => self::KIND_REF, 'source' => match (true) {
            isset(self::AI_HOSTS[$rh]) => self::AI_HOSTS[$rh],
            preg_match('/(^|\.)google\./', $rh) === 1 => 'Google',
            preg_match('/(^|\.)bing\.com$/', $rh) === 1 => 'Bing',
            preg_match('/duckduckgo\.com$|yahoo\.com$|ecosia\.org$|yandex\./', $rh) === 1 => 'Other search',
            default => 'Other sites',
        }];
    }

    private static function bare(string $host): string
    {
        return (string) preg_replace('/^www\./', '', strtolower(trim($host)));
    }
}

<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

/**
 * Скрипти рушія і віджет заявки — у блоках base.html.twig (engine_head_scripts, engine_body_scripts, lead_widget):
 * без паку все на місці, як було (характеристика); пак, що переносить свій сайт 1:1, вимикає їх (EngineBlocksOffTest).
 */
class EngineBlocksTest extends SeoTestCase
{
    /** @var array<string, string> маркер → що це */
    protected const MARKERS = [
        'var FORM_MSG' => 'тексти валідації форм',
        "var KEY = 'sv_src'" => 'джерело заявки',
        "event: 'phone_click'" => 'події dataLayer',
        'var MORE = ' => '«Читати далі» відгуків',
        '<div class="floating-cta">' => 'плаваюча кнопка',
        '<dialog class="lead-modal" id="lead-modal">' => 'модальна форма',
        "document.querySelector('.floating-cta')" => 'скрипт плаваючої кнопки',
    ];

    public function testEngineScriptsAndLeadWidgetByDefault(): void
    {
        foreach (['/', '/contacts/'] as $path) {
            $html = $this->page($path);
            foreach (self::MARKERS as $marker => $what) {
                self::assertSame(1, substr_count($html, $marker), $path . ': ' . $what);
            }
            self::assertSame(['<main>'], preg_match_all('~<main[^>]*>~', $html, $mm) > 0 ? $mm[0] : [], $path . ': <main> без атрибутів');
            self::assertSame(1, substr_count($html, 'action="/lead"') - substr_count($this->main($html), 'action="/lead"'), $path . ': форма /lead поза <main> — лише в модальному вікні');
        }
    }

    protected function page(string $path): string
    {
        $r = $this->http('GET', 'https://' . $this->apex . $path);
        self::assertSame(200, $r->getStatusCode(), $path);
        $html = (string) $r->getContent();
        self::assertStringContainsString('</footer>', $html);
        self::assertStringContainsString('</body>', $html);

        return $html;
    }

    protected function main(string $html): string
    {
        return preg_match('~<main[^>]*>(.*)</main>~s', $html, $m) === 1 ? $m[1] : '';
    }
}

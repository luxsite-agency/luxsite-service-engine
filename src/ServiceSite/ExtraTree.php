<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

/**
 * Дерево значень додаткових полів (колонка extra, див. ExtraFieldsTrait). Без схеми, лише за формою даних.
 *
 * Вузол поля — одне з двох:
 *   {uk: …, ru: …, en: …}   текст за мовами (text, textarea, html)
 *   {data: <значення>}      мовонезалежне значення або структура: рядок (select, url, number, checkbox, image, file),
 *                           список рядків (gallery), «рядок» {підключ: вузол} (group, link), список рядків (list)
 * Рядок списку й група — {підключ: вузол}, тому вкладеність довільна: list у list, group у list тощо.
 * Підключ `data` зарезервований (CustomFields це перевіряє).
 */
final class ExtraTree
{
    /** Прибирає порожнє на будь-якій глибині: рядки обрізаються, порожні масиви й значення зникають, списки переіндексуються. */
    public static function clean(mixed $value): mixed
    {
        if (\is_array($value)) {
            $list = array_is_list($value);
            $out = [];
            foreach ($value as $k => $v) {
                $v = self::clean($v);
                if ($v === null) {
                    continue;
                }
                if ($list) {
                    $out[] = $v;
                } else {
                    $out[(string) $k] = $v;
                }
            }

            return $out === [] ? null : $out;
        }
        if (\is_bool($value)) {
            return $value ? '1' : null;
        }
        if (\is_scalar($value)) {
            $s = trim((string) $value);

            return $s === '' ? null : $s;
        }

        return null;
    }

    /** Текст вузла мовою сторінки: ru → uk, якщо ru порожнє; en, es — без фолбеку на uk (як extraValue). */
    public static function pick(array $langs, string $locale): ?string
    {
        $key = self::pickKey($langs, $locale);
        $v = $key === null ? null : $langs[$key];

        return \is_string($v) ? $v : null;
    }

    /** Ключ мови в мапі {uk, ru, en, es}, з якого брати значення для мови сторінки (ті самі правила, що в pick); null — нема. */
    public static function pickKey(array $langs, string $locale): ?string
    {
        if (\in_array($locale, SiteLocales::OWN_CONTENT, true)) {
            return isset($langs[$locale]) ? $locale : null;
        }
        $lang = $locale === 'ru' ? 'ru' : 'uk';
        if (isset($langs[$lang])) {
            return $lang;
        }

        return isset($langs['uk']) ? 'uk' : null;
    }

    /**
     * Вузол → значення для шаблону: текст мовою сторінки, скаляр, список, або мапа {підключ: значення} (група, рядок списку).
     * null — нічого немає.
     */
    public static function resolveNode(mixed $node, string $locale): mixed
    {
        if (!\is_array($node)) {
            return null;
        }
        if (\array_key_exists('data', $node)) {
            return self::resolveData($node['data'], $locale);
        }

        return self::pick($node, $locale);
    }

    private static function resolveData(mixed $data, string $locale): mixed
    {
        if (!\is_array($data)) {
            return $data;
        }
        if (!array_is_list($data)) {
            return self::resolveRow($data, $locale);
        }
        $out = [];
        foreach ($data as $el) {
            $el = \is_array($el) ? self::resolveRow($el, $locale) : $el;
            if ($el !== [] && $el !== null) {
                $out[] = $el;
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $row {підключ: вузол} @return array<string, mixed> */
    private static function resolveRow(array $row, string $locale): array
    {
        $out = [];
        foreach ($row as $key => $node) {
            $v = self::resolveNode($node, $locale);
            if ($v !== null && $v !== [] && $v !== '') {
                $out[(string) $key] = $v;
            }
        }

        return $out;
    }
}

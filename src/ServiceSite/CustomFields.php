<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

use App\Entity\ServiceCategory;
use App\Entity\ServiceItem;
use App\Entity\ServicePage;
use App\Entity\ServicePost;
use App\Entity\ServiceTeamMember;
use App\Entity\ServiceWork;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Додаткові поля записів, які описує пак (app.custom_fields), без нових колонок і коду:
 *
 *   app.custom_fields:
 *       item:                                   # тип запису: item (послуга), post (стаття), category (розділ), page (сторінка), work (робота/кейс), member (майстер команди)
 *           - key: tonnage                      # [a-z0-9_]; значення — ExtraFieldsTrait::$extra[key] (ExtraTree)
 *             type: text                        # text (за умовчанням) | textarea | html | select | url | number | checkbox | image | file | gallery | link | group | list
 *             label: { uk: Вантажопідйомність, ru: Грузоподъёмность }
 *             suffix: { uk: ' т', ru: ' т' }    # дописується при показі (text, textarea, html, number)
 *             localized: true                   # text/textarea/html: true = окремі значення uk/ru/en…; false = одне (ru бере його ж)
 *             filter: false                     # true = поле для фільтра/групування списку (тема бере його значення)
 *             categories: [vehicle-type-transportation]   # лише для записів цих розділів (slug_uk); порожньо = усі
 *             options: [{value: a, label: {uk: А}}]       # select; або скорочено {a: А, b: Б}
 *             fields: [ {key, type, …} ]        # group і list: підполя, ті самі ключі опису; вкладеність довільна (list у list)
 *
 * Типи: select, url, number, checkbox, image, file — одне значення на всі мови; gallery — список зображень; link — група
 * {url, title (за мовами), target}; group — набір підполів; list — повторюваний рядок із підполями (порядок зберігається).
 * Підключ `data` зарезервований. Файли image/file/gallery пишуться в public/media/service_extra (ExtraMediaStorage).
 *
 * Шаблони: custom_fields(entity, locale) → [{key, label, value, raw, filter, type, data}] заповнених полів (Twig, ServiceSiteExtension),
 * custom_field(entity, key, locale) — значення одного поля (рядок, список чи вкладена мапа), entity.extraValue(key, locale) — сирий текст.
 * Адмінка: ExtraFieldsType (поля з'являються самі).
 */
final class CustomFields
{
    /** Текст за мовами: {uk, ru, en…} */
    public const array LANG_TYPES = ['text', 'textarea', 'html'];

    /** Одне значення на всі мови: {data: рядок} */
    public const array SCALAR_TYPES = ['select', 'url', 'number', 'checkbox', 'image', 'file'];

    /** Структури: {data: список|мапа} */
    public const array STRUCT_TYPES = ['gallery', 'link', 'group', 'list'];

    /** @var array<string, list<array<string, mixed>>> */
    private readonly array $defs;

    /** @param array<string, mixed> $config app.custom_fields */
    public function __construct(
        #[Autowire('%app.custom_fields%')]
        array $config = [],
    ) {
        $defs = [];
        foreach ($config as $type => $fields) {
            foreach ((array) $fields as $f) {
                $defs[(string) $type][] = self::normalize((array) $f, 'app.custom_fields.' . $type, false);
            }
        }
        $this->defs = $defs;
    }

    /**
     * Опис поля до єдиної форми (рекурсивно для fields).
     *
     * @param array<string, mixed> $f
     *
     * @return array{key: string, type: string, label: array<string, string>, suffix: array<string, string>, localized: bool, filter: bool, categories: list<string>, options: list<array{value: string, label: array<string, string>}>, fields: list<array<string, mixed>>}
     */
    public static function normalize(array $f, string $path, bool $nested): array
    {
        $key = (string) ($f['key'] ?? '');
        if (!preg_match('/^[a-z0-9_]{1,40}$/', $key)) {
            throw new \InvalidArgumentException(sprintf('%s: ключ поля «%s» — лише [a-z0-9_], до 40 символів.', $path, $key));
        }
        if ($nested && $key === 'data') {
            throw new \InvalidArgumentException(sprintf('%s: ключ підполя «data» зарезервований.', $path));
        }
        $type = (string) ($f['type'] ?? 'text');
        if (!\in_array($type, [...self::LANG_TYPES, ...self::SCALAR_TYPES, ...self::STRUCT_TYPES], true)) {
            throw new \InvalidArgumentException(sprintf('%s.%s: невідомий тип «%s».', $path, $key, $type));
        }
        $label = (array) ($f['label'] ?? []);
        $suffix = (array) ($f['suffix'] ?? []);

        $options = [];
        if ($type === 'select') {
            foreach ((array) ($f['options'] ?? []) as $k => $o) {
                if (\is_array($o)) {
                    $value = (string) ($o['value'] ?? (\is_string($k) ? $k : ''));
                    $ol = (array) ($o['label'] ?? []);
                } else {
                    $value = (string) $k;
                    $ol = ['uk' => (string) $o];
                }
                if ($value === '') {
                    throw new \InvalidArgumentException(sprintf('%s.%s: у варіанта select порожнє value.', $path, $key));
                }
                // без перекладу варіанта мова бере підпис uk (а не код значення)
                $ol += ['uk' => $value];
                $ol += ['ru' => $ol['uk'], 'en' => $ol['uk'], 'es' => $ol['en'] ?? $ol['uk']];
                $options[] = ['value' => $value, 'label' => self::labels($ol, $value)];
            }
            if ($options === []) {
                throw new \InvalidArgumentException(sprintf('%s.%s: для select потрібні options.', $path, $key));
            }
        }

        $fields = [];
        if ($type === 'link') {
            $fields = [
                self::normalize(['key' => 'url', 'type' => 'url', 'label' => ['uk' => 'Посилання', 'ru' => 'Ссылка', 'en' => 'URL']], $path . '.' . $key, true),
                self::normalize(['key' => 'title', 'type' => 'text', 'localized' => true, 'label' => ['uk' => 'Текст', 'ru' => 'Текст', 'en' => 'Title']], $path . '.' . $key, true),
                self::normalize(['key' => 'target', 'type' => 'select', 'label' => ['uk' => 'Відкривати', 'ru' => 'Открывать', 'en' => 'Target'], 'options' => [
                    ['value' => '_self', 'label' => ['uk' => 'У цьому вікні', 'ru' => 'В этом окне', 'en' => 'Same window']],
                    ['value' => '_blank', 'label' => ['uk' => 'У новому вікні', 'ru' => 'В новом окне', 'en' => 'New window']],
                ]], $path . '.' . $key, true),
            ];
        } elseif ($type === 'group' || $type === 'list') {
            $seen = [];
            foreach ((array) ($f['fields'] ?? []) as $sub) {
                $def = self::normalize((array) $sub, $path . '.' . $key, true);
                if (isset($seen[$def['key']])) {
                    throw new \InvalidArgumentException(sprintf('%s.%s: підключ «%s» повторюється.', $path, $key, $def['key']));
                }
                $seen[$def['key']] = true;
                $fields[] = $def;
            }
            if ($fields === []) {
                throw new \InvalidArgumentException(sprintf('%s.%s: для %s потрібні fields.', $path, $key, $type));
            }
        }

        return [
            'key' => $key,
            'type' => $type,
            'label' => self::labels($label, $key),
            'suffix' => ['uk' => (string) ($suffix['uk'] ?? ''), 'ru' => (string) ($suffix['ru'] ?? $suffix['uk'] ?? ''), 'en' => (string) ($suffix['en'] ?? ''), 'es' => (string) ($suffix['es'] ?? $suffix['en'] ?? '')],
            'localized' => (bool) ($f['localized'] ?? false),
            'filter' => (bool) ($f['filter'] ?? false),
            'categories' => array_values(array_map('strval', (array) ($f['categories'] ?? []))),
            'options' => $options,
            'fields' => $fields,
        ];
    }

    /** @param array<string, mixed> $l @return array<string, string> */
    private static function labels(array $l, string $fallback): array
    {
        return ['uk' => (string) ($l['uk'] ?? $fallback), 'ru' => (string) ($l['ru'] ?? $l['uk'] ?? $fallback), 'en' => (string) ($l['en'] ?? $fallback), 'es' => (string) ($l['es'] ?? $l['en'] ?? $fallback)];
    }

    /** Тип запису для сутності: item | post | category | page | work | member; null — сутність додаткових полів не має. */
    public static function typeOf(object $entity): ?string
    {
        return match (true) {
            $entity instanceof ServiceItem => 'item',
            $entity instanceof ServicePost => 'post',
            $entity instanceof ServiceCategory => 'category',
            $entity instanceof ServicePage => 'page',
            $entity instanceof ServiceWork => 'work',
            $entity instanceof ServiceTeamMember => 'member',
            default => null,
        };
    }

    /**
     * Описи полів типу; з $categorySlug — лише ті, що стосуються цього розділу (або всіх).
     *
     * @return list<array<string, mixed>>
     */
    public function definitions(string $type, ?string $categorySlug = null): array
    {
        $out = [];
        foreach ($this->defs[$type] ?? [] as $def) {
            if ($categorySlug === null || $def['categories'] === [] || \in_array($categorySlug, $def['categories'], true)) {
                $out[] = $def;
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    public function definition(string $type, string $key): ?array
    {
        foreach ($this->defs[$type] ?? [] as $def) {
            if ($def['key'] === $key) {
                return $def;
            }
        }

        return null;
    }

    public function has(string $type): bool
    {
        return ($this->defs[$type] ?? []) !== [];
    }

    /**
     * Заповнені поля запису для показу, у порядку з паку. Для структур (list, group, link, gallery) value/raw порожні,
     * значення — у data (вкладена мапа/список мовою сторінки).
     *
     * @return list<array{key: string, label: string, value: string, raw: string, filter: bool, type: string, data: mixed}>
     */
    public function display(object $entity, string $locale): array
    {
        $type = self::typeOf($entity);
        if ($type === null || !method_exists($entity, 'extraValue')) {
            return [];
        }
        $lang = \in_array($locale, ['ru', 'en', 'es'], true) ? $locale : 'uk';
        $cat = $entity instanceof ServiceItem ? $entity->getCategory()?->getSlugUk() : ($entity instanceof ServiceCategory ? $entity->getSlugUk() : null);
        $out = [];
        foreach ($this->definitions($type, $cat) as $def) {
            if (\in_array($def['type'], self::LANG_TYPES, true)) {
                $raw = $entity->extraValue($def['key'], $lang);
                if ($raw === null) {
                    continue;
                }
                $out[] = ['key' => $def['key'], 'label' => $def['label'][$lang], 'value' => $raw . $def['suffix'][$lang], 'raw' => $raw, 'filter' => $def['filter'], 'type' => $def['type'], 'data' => $raw];
                continue;
            }
            $data = $entity->extraData($def['key'], $lang);
            if ($data === null || $data === [] || $data === '') {
                continue;
            }
            $scalar = \is_scalar($data);
            $raw = $scalar ? (string) $data : '';
            $value = $raw;
            if ($scalar && $def['type'] === 'select') {
                $value = $this->optionLabel($def, $raw, $lang);
            } elseif ($scalar && $def['type'] === 'number') {
                $value = $raw . $def['suffix'][$lang];
            }
            $out[] = ['key' => $def['key'], 'label' => $def['label'][$lang], 'value' => $value, 'raw' => $raw, 'filter' => $def['filter'], 'type' => $def['type'], 'data' => $data];
        }

        return $out;
    }

    /** Значення одного поля запису мовою сторінки (рядок, список чи вкладена мапа); null — не заповнено або поля нема. */
    public function valueOf(object $entity, string $key, string $locale): mixed
    {
        $type = self::typeOf($entity);
        if ($type === null || !method_exists($entity, 'extraData')) {
            return null;
        }

        return $entity->extraData($key, \in_array($locale, ['ru', 'en', 'es'], true) ? $locale : 'uk');
    }

    /** @param array<string, mixed> $def */
    private function optionLabel(array $def, string $value, string $lang): string
    {
        foreach ($def['options'] as $o) {
            if ($o['value'] === $value) {
                return $o['label'][$lang];
            }
        }

        return $value;
    }

    /**
     * Значення поля з seed (YAML паку) → вузол extra. Скаляр лягає в усі мови $langs, мапа {uk, ru, en} — як є;
     * для group/link — мапа підполів, для list — список таких мап, для gallery — список шляхів; image/file — шлях чи URL.
     *
     * @param array<string, mixed> $def
     * @param list<string>         $langs
     *
     * @return array<string, mixed>|null
     */
    public function seedNode(array $def, mixed $value, array $langs): ?array
    {
        if ($value === null) {
            return null;
        }
        $type = $def['type'];
        if (\in_array($type, self::LANG_TYPES, true)) {
            if (\is_array($value)) {
                $bad = array_diff(array_keys($value), ['uk', 'ru', 'en', 'es']);
                if ($bad !== []) {
                    throw new \RuntimeException(sprintf('extra.%s — мови лише uk, ru, en, es.', $def['key']));
                }

                return ExtraTree::clean(array_map(static fn ($v): string => \is_scalar($v) ? (string) $v : '', $value));
            }

            return ExtraTree::clean(array_fill_keys($langs, (string) $value));
        }
        if (\in_array($type, self::SCALAR_TYPES, true)) {
            if (!\is_scalar($value)) {
                throw new \RuntimeException(sprintf('extra.%s (%s) — очікується одне значення.', $def['key'], $type));
            }
            $v = \is_bool($value) ? ($value ? '1' : '') : (string) $value;
            $data = ExtraTree::clean($v);

            return $data === null ? null : ['data' => $data];
        }
        if ($type === 'gallery') {
            $data = ExtraTree::clean(array_map(static fn ($v): string => (string) $v, array_values((array) $value)));

            return $data === null ? null : ['data' => $data];
        }
        if ($type === 'list') {
            if (!\is_array($value) || !array_is_list($value)) {
                throw new \RuntimeException(sprintf('extra.%s — для list очікується список рядків.', $def['key']));
            }
            $rows = [];
            foreach ($value as $row) {
                $r = $this->seedRow($def['fields'], (array) $row, $langs, $def['key']);
                if ($r !== []) {
                    $rows[] = $r;
                }
            }

            return $rows === [] ? null : ['data' => $rows];
        }
        // group, link
        $row = $this->seedRow($def['fields'], (array) $value, $langs, $def['key']);

        return $row === [] ? null : ['data' => $row];
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed>       $row
     * @param list<string>               $langs
     *
     * @return array<string, array<string, mixed>>
     */
    private function seedRow(array $fields, array $row, array $langs, string $path): array
    {
        $known = array_column($fields, 'key');
        foreach (array_keys($row) as $k) {
            if (!\in_array((string) $k, $known, true)) {
                throw new \RuntimeException(sprintf('extra.%s — невідоме підполе «%s» (є: %s).', $path, $k, implode(', ', $known)));
            }
        }
        $out = [];
        foreach ($fields as $sub) {
            if (!\array_key_exists($sub['key'], $row)) {
                continue;
            }
            $node = $this->seedNode($sub, $row[$sub['key']], $langs);
            if ($node !== null) {
                $out[$sub['key']] = $node;
            }
        }

        return $out;
    }
}

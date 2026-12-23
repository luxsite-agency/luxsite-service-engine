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
use App\Entity\ServiceSite;
use App\EventSubscriber\ServiceHostSubscriber;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Додаткові поля записів, які описує пак (app.custom_fields), без нових колонок і коду:
 *
 *   app.custom_fields:
 *       item:                                   # тип запису: item (послуга), post (стаття), category (розділ), page (сторінка), work (робота/кейс), member (майстер команди)
 *           - key: tonnage                      # [a-z0-9_]; значення — ExtraFieldsTrait::$extra[key] (ExtraTree)
 *             type: text                        # text (за умовчанням) | textarea | html | string | select | url | number | checkbox | image | file | gallery | link | group | list | blocks | records
 *             label: { uk: Вантажопідйомність, ru: Грузоподъёмность }
 *             suffix: { uk: ' т', ru: ' т' }    # дописується при показі (text, textarea, html, number)
 *             localized: true                   # text/textarea/html: true = окремі значення uk/ru/en…; false = одне (ru бере його ж)
 *             filter: false                     # true = поле для фільтра/групування списку (тема бере його значення)
 *             categories: [vehicle-type-transportation]   # лише для записів цих розділів (slug_uk); порожньо = усі
 *             options: [{value: a, label: {uk: А}}]       # select; або скорочено {a: А, b: Б}
 *             fields: [ {key, type, …} ]        # group і list: підполя, ті самі ключі опису; вкладеність довільна (list у list)
 *             show_if: {field: <сусіднє підполе>, equals: <значення|список>}   # підполе видно лише за умови (без equals — коли сусіднє заповнене)
 *             of: member                        # records: тип записів, які редактор обирає прямо тут (ключі Relations::TYPES), порядок зберігається
 *             types: [ {key, label, fields} ]   # blocks: типи блоків; shared: {page: slug} — службова сторінка з глобальними блоками (docs/site-pack.md)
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
    public const array SCALAR_TYPES = ['select', 'url', 'number', 'checkbox', 'image', 'file', 'string'];

    /** Структури: {data: список|мапа} */
    public const array STRUCT_TYPES = ['gallery', 'link', 'group', 'list', 'blocks', 'langs', 'records'];

    /** Типи, що можуть мати окреме значення для кожної мови (localized: true): {data: {uk: вузол, ru: вузол…}}; у link мовний лише url */
    public const array LOCALIZABLE_TYPES = ['select', 'url', 'image', 'file', 'gallery', 'list'];

    /** Службові ключі рядка blocks (сам рядок — {підключ: вузол}) */
    public const array BLOCK_META = ['type', 'disabled', 'langs', 'name', 'shared', 'fields'];

    /** @var array<string, list<array<string, mixed>>> */
    private readonly array $defs;

    /** @var array<string, array<string, array<string, mixed>>> кеш глобальних блоків: «сайт|slug» → назва → рядок */
    private array $sharedCache = [];

    /** @param array<string, mixed> $config app.custom_fields */
    public function __construct(
        #[Autowire('%app.custom_fields%')]
        array $config = [],
        private readonly ?EntityManagerInterface $em = null,
        private readonly ?RequestStack $requests = null,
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
     * @return array{key: string, type: string, label: array<string, string>, suffix: array<string, string>, localized: bool, show_if: array{field: string, equals: list<string>}|null, shared: array{page: string}|null, filter: bool, categories: list<string>, options: list<array{value: string, label: array<string, string>}>, fields: list<array<string, mixed>>}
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
        $of = null;
        if ($type === 'records') {
            $of = (string) ($f['of'] ?? '');
            if (!isset(Relations::TYPES[$of])) {
                throw new \InvalidArgumentException(sprintf('%s.%s: для records потрібен of: %s.', $path, $key, implode(' | ', array_keys(Relations::TYPES))));
            }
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
        $shared = null;
        if ($type === 'link') {
            $fields = [
                self::normalize(['key' => 'url', 'type' => 'url', 'localized' => (bool) ($f['localized'] ?? false), 'label' => ['uk' => 'Посилання', 'ru' => 'Ссылка', 'en' => 'URL']], $path . '.' . $key, true),
                self::normalize(['key' => 'title', 'type' => 'text', 'localized' => true, 'label' => ['uk' => 'Текст', 'ru' => 'Текст', 'en' => 'Title']], $path . '.' . $key, true),
                self::normalize(['key' => 'target', 'type' => 'select', 'label' => ['uk' => 'Відкривати', 'ru' => 'Открывать', 'en' => 'Target'], 'options' => [
                    ['value' => '_self', 'label' => ['uk' => 'У цьому вікні', 'ru' => 'В этом окне', 'en' => 'Same window']],
                    ['value' => '_blank', 'label' => ['uk' => 'У новому вікні', 'ru' => 'В новом окне', 'en' => 'New window']],
                ]], $path . '.' . $key, true),
            ];
        } elseif ($type === 'blocks') {
            $seen = [];
            foreach ((array) ($f['types'] ?? []) as $bt) {
                $bt = (array) $bt;
                $bt['type'] = 'group';
                $def = self::normalize($bt, $path . '.' . $key, true);
                if (isset($seen[$def['key']])) {
                    throw new \InvalidArgumentException(sprintf('%s.%s: тип блока «%s» повторюється.', $path, $key, $def['key']));
                }
                $seen[$def['key']] = true;
                $fields[] = $def;
            }
            if ($fields === []) {
                throw new \InvalidArgumentException(sprintf('%s.%s: для blocks потрібні types.', $path, $key));
            }
            if (isset($f['shared'])) {
                $page = (string) (\is_array($f['shared']) ? ($f['shared']['page'] ?? '') : $f['shared']);
                if ($page === '') {
                    throw new \InvalidArgumentException(sprintf('%s.%s: shared — slug службової сторінки (shared: {page: slug}).', $path, $key));
                }
                $shared = ['page' => $page];
            }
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
            'show_if' => self::showIf($f['show_if'] ?? null, $path . '.' . $key),
            'shared' => $shared,
            'label' => self::labels($label, $key),
            'suffix' => ['uk' => (string) ($suffix['uk'] ?? ''), 'ru' => (string) ($suffix['ru'] ?? $suffix['uk'] ?? ''), 'en' => (string) ($suffix['en'] ?? ''), 'es' => (string) ($suffix['es'] ?? $suffix['en'] ?? '')],
            'localized' => (bool) ($f['localized'] ?? false),
            'filter' => (bool) ($f['filter'] ?? false),
            'categories' => array_values(array_map('strval', (array) ($f['categories'] ?? []))),
            'options' => $options,
            'fields' => $fields,
            'of' => $of,
        ];
    }

    /**
     * show_if: {field: <підключ-сусід>, equals: значення | [значення…]} (in — синонім equals); без equals — «сусіда заповнено».
     *
     * @return array{field: string, equals: list<string>}|null
     */
    private static function showIf(mixed $s, string $where): ?array
    {
        if ($s === null || $s === [] || $s === '') {
            return null;
        }
        if (!\is_array($s) || !\is_string($s['field'] ?? null) || preg_match('/^[a-z0-9_]{1,40}$/', $s['field']) !== 1) {
            throw new \InvalidArgumentException(sprintf('%s: show_if — {field: <ключ підполя>, equals: <значення або список>}.', $where));
        }
        $eq = $s['equals'] ?? $s['in'] ?? [];

        return ['field' => $s['field'], 'equals' => array_values(array_map('strval', (array) $eq))];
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
            $data = $this->resolve($def, $entity->getExtra()[$def['key']] ?? null, $lang, $entity);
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
            $row = ['key' => $def['key'], 'label' => $def['label'][$lang], 'value' => $value, 'raw' => $raw, 'filter' => $def['filter'], 'type' => $def['type'], 'data' => $data];
            if (!$scalar) {
                // структури (blocks, list, gallery, records…): що з них показати типовому шаблону (services/partials/_parts.html.twig)
                $row['parts'] = $this->parts($def, $data);
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * Показуваний вміст структурного значення (результату resolve) у порядку полів паку: тексти, html, зображення,
     * посилання й записи. Перемикачі (select, checkbox, number) — налаштування блока, не вміст.
     *
     * @param array<string, mixed> $def
     *
     * @return list<array{kind: string, value: mixed}>
     */
    private function parts(array $def, mixed $data): array
    {
        if ($data === null || $data === '' || $data === []) {
            return [];
        }
        switch ($def['type']) {
            case 'text':
            case 'textarea':
            case 'string':
                return \is_scalar($data) ? [['kind' => 'text', 'value' => (string) $data]] : [];
            case 'html':
                return \is_scalar($data) ? [['kind' => 'html', 'value' => (string) $data]] : [];
            case 'image':
                return \is_string($data) ? [['kind' => 'image', 'value' => $data]] : [];
            case 'gallery':
                return array_values(array_map(static fn ($v): array => ['kind' => 'image', 'value' => (string) $v], (array) $data));
            case 'file':
            case 'url':
                return \is_string($data) ? [['kind' => 'link', 'value' => ['url' => $data, 'title' => basename($data)]]] : [];
            case 'link':
                return isset($data['url']) ? [['kind' => 'link', 'value' => $data + ['title' => $data['url']]]] : [];
            case 'records':
                return [['kind' => 'records', 'value' => $data]];
            case 'group':
                $out = [];
                foreach ($def['fields'] as $sub) {
                    $out = [...$out, ...$this->parts($sub, $data[$sub['key']] ?? null)];
                }

                return $out;
            case 'list':
                $out = [];
                foreach ((array) $data as $row) {
                    $out = [...$out, ...$this->parts(['type' => 'group'] + $def, $row)];
                }

                return $out;
            case 'blocks':
                $types = array_column($def['fields'], null, 'key');
                $out = [];
                foreach ((array) $data as $block) {
                    if (isset($types[$block['type']])) {
                        $out = [...$out, ...$this->parts($types[$block['type']], $block['data'])];
                    }
                }

                return $out;
        }

        return [];
    }

    /** Значення одного поля запису мовою сторінки (рядок, список чи вкладена мапа); null — не заповнено або поля нема. */
    public function valueOf(object $entity, string $key, string $locale): mixed
    {
        $type = self::typeOf($entity);
        if ($type === null || !method_exists($entity, 'extraData')) {
            return null;
        }

        $lang = \in_array($locale, ['ru', 'en', 'es'], true) ? $locale : 'uk';
        $def = $this->definition($type, $key);
        if ($def === null) {
            return $entity->extraData($key, $lang);
        }
        $v = $this->resolve($def, $entity->getExtra()[$key] ?? null, $lang, $entity);

        return $v === [] || $v === '' ? null : $v;
    }

    /**
     * Вузол extra → значення для шаблону за описом поля: мова сторінки (localized), приховані show_if підполя не віддаються,
     * blocks → тільки активні блоки цієї мови з підставленими глобальними блоками.
     *
     * @param array<string, mixed> $def
     */
    public function resolve(array $def, mixed $node, string $lang, ?object $entity = null): mixed
    {
        if (!\is_array($node)) {
            return null;
        }
        $type = $def['type'];
        if (\in_array($type, self::LANG_TYPES, true)) {
            return ExtraTree::pick($node, $lang);
        }
        if (!\array_key_exists('data', $node)) {
            return null;
        }
        $data = $node['data'];
        if ($def['localized'] && \in_array($type, self::LOCALIZABLE_TYPES, true) && self::isLangMap($data)) {
            $key = ExtraTree::pickKey($data, $lang);

            return $key === null ? null : $this->resolve(['localized' => false] + $def, $data[$key], $lang, $entity);
        }
        if (!\is_array($data)) {
            return $data;
        }

        return match ($type) {
            'group', 'link' => $this->resolveRow($def['fields'], $data, $lang, $entity),
            'list' => $this->resolveRows($def['fields'], $data, $lang, $entity),
            'blocks' => $this->resolveBlocks($def, $data, $lang, $entity),
            // посилання на записи в обраному порядку; самі записи — Twig records()
            'records' => array_values(array_map(static fn ($id): string => $def['of'] . ':' . $id, array_filter($data, static fn ($id): bool => \is_scalar($id) && ctype_digit((string) $id)))),
            default => $data,
        };
    }

    /** {uk: …, ru: …}: мапа мов (а не звичайне значення чи список) */
    public static function isLangMap(mixed $data): bool
    {
        return \is_array($data) && $data !== [] && !array_is_list($data) && array_diff(array_keys($data), ['uk', 'ru', 'en', 'es']) === [];
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed>       $row
     *
     * @return array<string, mixed>
     */
    private function resolveRow(array $fields, array $row, string $lang, ?object $entity): array
    {
        $out = [];
        foreach ($fields as $sub) {
            $k = $sub['key'];
            if (!isset($row[$k]) || ($sub['show_if'] !== null && !self::shown($sub['show_if'], $row))) {
                continue;
            }
            $v = $this->resolve($sub, $row[$k], $lang, $entity);
            if ($v !== null && $v !== [] && $v !== '') {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @param array<mixed>               $rows
     *
     * @return list<array<string, mixed>>
     */
    private function resolveRows(array $fields, array $rows, string $lang, ?object $entity): array
    {
        $out = [];
        foreach ($rows as $row) {
            $r = \is_array($row) ? $this->resolveRow($fields, $row, $lang, $entity) : [];
            if ($r !== []) {
                $out[] = $r;
            }
        }

        return $out;
    }

    /** show_if: значення сусіднього підполя серед equals; без equals — сусіда заповнено. @param array{field: string, equals: list<string>} $cond @param array<string, mixed> $row */
    private static function shown(array $cond, array $row): bool
    {
        $v = self::scalarOf($row[$cond['field']] ?? null);

        return $cond['equals'] === [] ? $v !== '' : \in_array($v, $cond['equals'], true);
    }

    /** Вузол → рядок для порівняння в show_if: скаляр, перше значення мапи мов, '1' для непорожнього списку. */
    private static function scalarOf(mixed $node): string
    {
        if (!\is_array($node) || $node === []) {
            return '';
        }
        if (\array_key_exists('data', $node)) {
            $d = $node['data'];
            if (\is_scalar($d)) {
                return (string) $d;
            }
            if (self::isLangMap($d)) {
                return self::scalarOf(reset($d));
            }

            return \is_array($d) && $d !== [] ? '1' : '';
        }
        $v = $node['uk'] ?? reset($node);

        return \is_scalar($v) ? (string) $v : '';
    }

    /**
     * Рядок blocks: {type, disabled, langs, name, shared, fields} (усі — вузли). Віддається [{type, name, shared, data}] лише активних блоків
     * цієї мови; shared = назва глобального блока: тип і дані беруться з його рядка на службовій сторінці.
     *
     * @param array<string, mixed> $def
     * @param array<mixed>         $rows
     *
     * @return list<array{type: string, name: ?string, shared: ?string, data: array<string, mixed>}>
     */
    private function resolveBlocks(array $def, array $rows, string $lang, ?object $entity): array
    {
        $global = $def['shared'] !== null && $entity !== null ? $this->sharedRows($def, $entity) : [];
        $out = [];
        foreach ($rows as $row) {
            if (!\is_array($row) || !self::blockActive($row, $lang)) {
                continue;
            }
            $ref = self::metaText($row['shared'] ?? null);
            $src = $row;
            if ($ref !== null) {
                $src = $global[$ref] ?? null;
                if ($src === null || !self::blockActive($src, $lang, true)) {
                    continue;
                }
            }
            $type = (string) ($src['type']['data'] ?? '');
            $typeDef = null;
            foreach ($def['fields'] as $t) {
                if ($t['key'] === $type) {
                    $typeDef = $t;
                }
            }
            if ($typeDef === null) {
                continue;
            }
            $fields = $src['fields']['data'] ?? [];
            $out[] = [
                'type' => $type,
                'name' => self::metaText($row['name'] ?? null) ?? ($ref !== null ? self::metaText($src['name'] ?? null) : null),
                'shared' => $ref,
                'data' => $this->resolveRow($typeDef['fields'], \is_array($fields) ? $fields : [], $lang, $entity),
            ];
        }

        return $out;
    }

    /** @param array<string, mixed> $row */
    private static function blockActive(array $row, string $lang, bool $ignoreLangs = false): bool
    {
        if (self::scalarOf($row['disabled'] ?? null) === '1') {
            return false;
        }
        $langs = $row['langs']['data'] ?? [];

        return $ignoreLangs || !\is_array($langs) || $langs === [] || \in_array($lang, $langs, true);
    }

    private static function metaText(mixed $node): ?string
    {
        $v = \is_array($node) ? ($node['data'] ?? null) : null;

        return \is_string($v) && $v !== '' ? $v : null;
    }

    /**
     * Назви глобальних блоків для вибору у формі запису: {ключ поля blocks: [назва…]} за службовою сторінкою сайту запису.
     *
     * @return array<string, list<string>>
     */
    public function sharedNames(object $entity, string $recordType): array
    {
        $out = [];
        foreach ($this->definitions($recordType) as $def) {
            if ($def['type'] === 'blocks' && $def['shared'] !== null) {
                $out[$def['key']] = array_keys($this->sharedRows($def, $entity));
            }
        }

        return $out;
    }

    /**
     * Глобальні блоки: рядки поля того ж ключа на службовій сторінці сайту запису (def.shared.page = slug_uk), за назвою.
     *
     * @param array<string, mixed> $def
     *
     * @return array<string, array<string, mixed>>
     */
    private function sharedRows(array $def, object $entity): array
    {
        $site = $this->siteOf($entity);
        if ($this->em === null || $site === null) {
            return [];
        }
        $cacheKey = ($site->getId() ?? 'o' . spl_object_id($site)) . '|' . $def['shared']['page'] . '|' . $def['key'];
        if (!isset($this->sharedCache[$cacheKey])) {
            $page = $this->sharedPage($def, $entity);
            $rows = [];
            $list = $page?->getExtra()[$def['key']]['data'] ?? [];
            foreach (\is_array($list) ? $list : [] as $row) {
                $name = \is_array($row) ? self::metaText($row['name'] ?? null) : null;
                if ($name !== null) {
                    $rows[$name] = $row;
                }
            }
            $this->sharedCache[$cacheKey] = $rows;
        }

        return $this->sharedCache[$cacheKey];
    }

    /**
     * Сайт запису: власний або через місто. Запис без міста (кейс «для всіх міст») — сайт запиту, інакше сайт його
     * послуги, інакше єдиний сайт розгортання; null — визначити нема з чого.
     */
    public function siteOf(object $entity): ?ServiceSite
    {
        $own = method_exists($entity, 'getSite') ? $entity->getSite() : (method_exists($entity, 'getCity') ? $entity->getCity()?->getSite() : null);
        if ($own !== null) {
            return $own;
        }
        $current = $this->requests?->getMainRequest()?->attributes->get(ServiceHostSubscriber::ATTR_SITE);
        if ($current instanceof ServiceSite) {
            return $current;
        }
        $fromItem = method_exists($entity, 'getItem') ? $entity->getItem()?->getSite() : null;
        if ($fromItem !== null) {
            return $fromItem;
        }
        $sites = $this->em?->getRepository(ServiceSite::class)->findBy([], null, 2) ?? [];

        return \count($sites) === 1 ? $sites[0] : null;
    }

    /** Службова сторінка з глобальними блоками сайту запису. @param array<string, mixed> $def */
    private function sharedPage(array $def, object $entity): ?ServicePage
    {
        $site = $this->siteOf($entity);
        if ($this->em === null || $site === null || $def['shared'] === null) {
            return null;
        }

        return $this->em->getRepository(ServicePage::class)->findOneBy(['site' => $site, 'slugUk' => $def['shared']['page']]);
    }

    /** Чи це сама службова сторінка глобальних блоків (на ній блоки не можна «робити глобальними»). */
    public function isSharedPage(object $entity, string $recordType): bool
    {
        if (!$entity instanceof ServicePage) {
            return false;
        }
        foreach ($this->definitions($recordType) as $def) {
            if ($def['type'] === 'blocks' && $def['shared'] !== null && $entity->getSlugUk() === $def['shared']['page']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Скільки записів сайту посилається на кожен глобальний блок: {ключ поля blocks: {назва: кількість}}.
     * Запис, що посилається на блок кілька разів, рахується один раз.
     *
     * @return array<string, array<string, int>>
     */
    public function sharedUsage(object $entity, string $recordType): array
    {
        return array_map(static fn (array $names): array => array_map(\count(...), $names), $this->sharedUsedOn($entity, $recordType));
    }

    /**
     * Самі записи, на яких стоїть кожен глобальний блок: {ключ поля blocks: {назва: [запис…]}}.
     *
     * @return array<string, array<string, list<object>>>
     */
    public function sharedUsedOn(object $entity, string $recordType): array
    {
        // форма редагування збирає це кілька разів за запит (закладки «Блоки» і «Додаткові поля»): рахуємо один раз
        $key = $recordType . '#' . ($this->siteOf($entity)?->getId() ?? 0);

        return $this->usageMemo[$key] ??= $this->computeSharedUsage($entity, $recordType);
    }

    /** @var array<string, array<string, array<string, list<object>>>> */
    private array $usageMemo = [];

    /** @return array<string, array<string, list<object>>> */
    private function computeSharedUsage(object $entity, string $recordType): array
    {
        $site = $this->siteOf($entity);
        $out = [];
        if ($this->em === null || $site === null) {
            return $out;
        }
        $keys = [];
        foreach ($this->definitions($recordType) as $def) {
            if ($def['type'] === 'blocks' && $def['shared'] !== null) {
                $keys[] = $def['key'];
                $out[$def['key']] = [];
            }
        }
        if ($keys === []) {
            return $out;
        }
        foreach ([ServiceItem::class, ServiceCategory::class, ServicePage::class, ServicePost::class, ServiceWork::class, ServiceTeamMember::class] as $class) {
            $q = $this->em->createQueryBuilder()->select('e')->from($class, 'e')->where('e.extra LIKE :m')->setParameter('m', '%"shared"%');
            foreach ($q->getQuery()->toIterable() as $e) {
                $own = $this->siteOf($e);
                if ($own !== null && $own->getId() !== $site->getId()) {
                    continue;
                }
                foreach ($keys as $key) {
                    $names = [];
                    foreach ((array) ($e->getExtra()[$key]['data'] ?? []) as $row) {
                        $n = \is_array($row) ? self::metaText($row['shared'] ?? null) : null;
                        if ($n !== null) {
                            $names[$n] = true;
                        }
                    }
                    foreach (array_keys($names) as $n) {
                        $out[$key][$n][] = $e;
                    }
                }
            }
        }

        return $out;
    }

    /** Slug-и службових сторінок з глобальними блоками, описані паком (меню «Глобальні блоки»). @return list<string> */
    public function sharedPageSlugs(): array
    {
        $out = [];
        foreach ($this->defs as $defs) {
            foreach ($defs as $def) {
                if ($def['type'] === 'blocks' && $def['shared'] !== null) {
                    $out[$def['shared']['page']] = true;
                }
            }
        }

        return array_map('strval', array_keys($out));
    }

    /**
     * Дії з блоками, відмічені у формі прапорцями: «Зробити глобальним» (make_shared: блок переходить на службову сторінку,
     * у записі лишається посилання) і «Зробити власну копію» (make_own: дані глобального блока копіюються в запис).
     * Прапорці в extra не зберігаються. Повертає повідомлення для користувача: [рівень, текст].
     *
     * @return list<array{0: string, 1: string}>
     */
    public function applyBlockActions(object $entity, string $recordType): array
    {
        $this->usageMemo = []; // блоки змінюються: лічильник використання треба перерахувати
        $msgs = [];
        $extra = method_exists($entity, 'getExtra') ? $entity->getExtra() : null;
        if (!\is_array($extra)) {
            return $msgs;
        }
        foreach ($this->definitions($recordType) as $def) {
            $key = $def['key'];
            if ($def['type'] !== 'blocks' || !\is_array($extra[$key]['data'] ?? null)) {
                continue;
            }
            $global = $def['shared'] !== null ? $this->sharedRows($def, $entity) : [];
            $page = $this->sharedPage($def, $entity);
            $canShare = $page !== null && !$this->isSharedPage($entity, $recordType);
            $added = [];
            $rows = [];
            foreach ($extra[$key]['data'] as $row) {
                if (!\is_array($row)) {
                    $rows[] = $row;
                    continue;
                }
                $makeOwn = self::metaText($row['make_own'] ?? null) !== null;
                $makeShared = self::metaText($row['make_shared'] ?? null) !== null;
                unset($row['make_own'], $row['make_shared']);
                $ref = self::metaText($row['shared'] ?? null);
                if ($ref !== null && $makeOwn) {
                    $src = $global[$ref] ?? null;
                    if ($src === null) {
                        $msgs[] = ['warning', sprintf('Глобальний блок «%s» не знайдено: власну копію не створено.', $ref)];
                    } else {
                        $row = array_filter(['type' => $src['type'] ?? null, 'name' => $src['name'] ?? null, 'fields' => $src['fields'] ?? null, 'langs' => $row['langs'] ?? null, 'disabled' => $row['disabled'] ?? null]);
                        $msgs[] = ['success', sprintf('Блок «%s» тепер власний: копія даних глобального блока, зміни в глобальному його більше не зачіпають.', $ref)];
                    }
                } elseif ($ref === null && $makeShared) {
                    $name = self::metaText($row['name'] ?? null);
                    if (!$canShare) {
                        $msgs[] = ['warning', 'Блок не зроблено глобальним: службової сторінки глобальних блоків немає (або це вона сама).'];
                    } elseif ($name === null || !isset($row['type'])) {
                        $msgs[] = ['warning', 'Щоб зробити блок глобальним, оберіть тип і впишіть назву: блок лишився власним.'];
                    } elseif (isset($global[$name]) || isset($added[$name])) {
                        $msgs[] = ['warning', sprintf('Назва «%s» вже є серед глобальних блоків: блок лишився власним, змініть назву.', $name)];
                    } else {
                        $added[$name] = array_filter(['type' => $row['type'], 'name' => $row['name'], 'fields' => $row['fields'] ?? null]);
                        $row = array_filter(['shared' => ['data' => $name], 'langs' => $row['langs'] ?? null, 'disabled' => $row['disabled'] ?? null]);
                        $msgs[] = ['success', sprintf('Блок «%s» тепер глобальний: його дані на службовій сторінці «%s», тут лишилося посилання.', $name, $page->getTitleUk())];
                    }
                }
                $rows[] = $row;
            }
            if ($added !== [] && $page !== null) {
                $pe = $page->getExtra() ?? [];
                $list = \is_array($pe[$key]['data'] ?? null) ? $pe[$key]['data'] : [];
                $pe[$key] = ['data' => [...$list, ...array_values($added)]];
                $page->setExtra($pe);
                $this->em?->persist($page);
                $this->sharedCache = [];
            }
            $extra[$key] = ['data' => $rows];
        }
        $entity->setExtra($extra);

        return $msgs;
    }

    /**
     * Пройти всі поля records у extra (на будь-якій глибині) й замінити кожне значення: $fn(тип, значення) → значення.
     *
     * @param array<string, mixed>                              $extra
     * @param \Closure(string, list<string>): list<string> $fn
     *
     * @return array<string, mixed>
     */
    public function mapRecords(string $recordType, array $extra, \Closure $fn): array
    {
        foreach ($this->definitions($recordType) as $def) {
            if (\is_array($extra[$def['key']] ?? null)) {
                $extra[$def['key']] = $this->mapNode($def, $extra[$def['key']], $fn);
            }
        }

        return $extra;
    }

    /**
     * @param array<string, mixed> $def
     * @param array<mixed>         $node
     *
     * @return array<mixed>
     */
    private function mapNode(array $def, array $node, \Closure $fn): array
    {
        $type = $def['type'];
        if (!\is_array($node['data'] ?? null)) {
            return $node;
        }
        if ($def['localized'] && \in_array($type, self::LOCALIZABLE_TYPES, true) && self::isLangMap($node['data'])) {
            foreach ($node['data'] as $l => $v) {
                $node['data'][$l] = $this->mapNode(['localized' => false] + $def, (array) $v, $fn);
            }

            return $node;
        }
        $row = function (array $fields, array $data) use ($fn): array {
            foreach ($fields as $sub) {
                if (\is_array($data[$sub['key']] ?? null)) {
                    $data[$sub['key']] = $this->mapNode($sub, $data[$sub['key']], $fn);
                }
            }

            return $data;
        };
        if ($type === 'records') {
            $node['data'] = $fn($def['of'], array_values($node['data']));
        } elseif ($type === 'group' || $type === 'link') {
            $node['data'] = $row($def['fields'], $node['data']);
        } elseif ($type === 'list') {
            foreach ($node['data'] as $i => $r) {
                $node['data'][$i] = $row($def['fields'], (array) $r);
            }
        } elseif ($type === 'blocks') {
            $types = array_column($def['fields'], null, 'key');
            foreach ($node['data'] as $i => $block) {
                $t = (string) ($block['type']['data'] ?? '');
                if (isset($types[$t]) && \is_array($block['fields']['data'] ?? null)) {
                    $node['data'][$i]['fields']['data'] = $row($types[$t]['fields'], $block['fields']['data']);
                }
            }
        }

        return $node;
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
        if ($def['localized'] && \in_array($type, self::LOCALIZABLE_TYPES, true) && self::isLangMap($value)) {
            // {uk: …, ru: …}: окреме значення на мову; решта (скаляр, список) — одне на всі мови, як без localized
            $per = [];
            foreach ((array) $value as $l => $v) {
                $node = $this->seedNode(['localized' => false] + $def, $v, $langs);
                if ($node !== null) {
                    $per[(string) $l] = $node;
                }
            }

            return $per === [] ? null : ['data' => $per];
        }
        if ($type === 'langs') {
            $list = ExtraTree::clean(array_values(array_map('strval', (array) $value)));

            return $list === null ? null : ['data' => $list];
        }
        if ($type === 'blocks') {
            return $this->seedBlocks($def, $value, $langs);
        }
        if ($type === 'records') {
            // слаги записів; «~» — ще не ід: seed замінює їх після запису всіх записів файлу (mapRecords)
            $list = array_values(array_filter(array_map(static fn ($v): string => trim((string) $v), (array) $value), static fn (string $v): bool => $v !== ''));

            return $list === [] ? null : ['data' => array_map(static fn (string $v): string => '~' . $v, $list)];
        }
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
     * blocks з seed: список рядків {type, data|fields: {підполя типу}, enabled?, langs?, name?, shared?}.
     * Рядок shared: <назва> бере тип і дані з глобального блока, власні дані не потрібні.
     *
     * @param array<string, mixed> $def
     * @param list<string>         $langs
     *
     * @return array<string, mixed>|null
     */
    private function seedBlocks(array $def, mixed $value, array $langs): ?array
    {
        if (!\is_array($value) || !array_is_list($value)) {
            throw new \RuntimeException(sprintf('extra.%s — для blocks очікується список блоків.', $def['key']));
        }
        $types = array_column($def['fields'], null, 'key');
        $rows = [];
        foreach ($value as $i => $b) {
            $b = (array) $b;
            $where = sprintf('extra.%s[%d]', $def['key'], $i);
            $bad = array_diff(array_keys($b), ['type', 'data', 'fields', 'enabled', 'disabled', 'langs', 'name', 'shared']);
            if ($bad !== []) {
                throw new \RuntimeException(sprintf('%s — невідомий ключ «%s» (є: type, data, enabled, langs, name, shared).', $where, reset($bad)));
            }
            $row = [];
            $shared = isset($b['shared']) ? trim((string) $b['shared']) : '';
            if ($shared !== '') {
                if (isset($b['type']) || isset($b['data']) || isset($b['fields'])) {
                    throw new \RuntimeException(sprintf('%s — рядок shared не має type/data: їх бере глобальний блок.', $where));
                }
                if ($def['shared'] === null) {
                    throw new \RuntimeException(sprintf('%s — shared не ввімкнено в описі поля (shared: {page: …}).', $where));
                }
                $row['shared'] = ['data' => $shared];
            } else {
                $type = (string) ($b['type'] ?? '');
                if (!isset($types[$type])) {
                    throw new \RuntimeException(sprintf('%s — тип «%s» невідомий (є: %s).', $where, $type, implode(', ', array_keys($types))));
                }
                $row['type'] = ['data' => $type];
                $fields = $this->seedRow($types[$type]['fields'], (array) ($b['data'] ?? $b['fields'] ?? []), $langs, $where);
                if ($fields !== []) {
                    $row['fields'] = ['data' => $fields];
                }
            }
            if (isset($b['name']) && trim((string) $b['name']) !== '') {
                $row['name'] = ['data' => trim((string) $b['name'])];
            }
            if (($b['disabled'] ?? false) || (isset($b['enabled']) && !$b['enabled'])) {
                $row['disabled'] = ['data' => '1'];
            }
            $bl = ExtraTree::clean(array_values(array_map('strval', (array) ($b['langs'] ?? []))));
            if ($bl !== null && array_diff($bl, ['uk', 'ru', 'en', 'es']) !== []) {
                throw new \RuntimeException(sprintf('%s — langs лише uk, ru, en, es.', $where));
            }
            if ($bl !== null) {
                $row['langs'] = ['data' => $bl];
            }
            $rows[] = $row;
        }

        return $rows === [] ? null : ['data' => $rows];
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

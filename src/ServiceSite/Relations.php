<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

use App\Entity\ServiceCategory;
use App\Entity\ServiceDistrict;
use App\Entity\ServiceItem;
use App\Entity\ServicePage;
use App\Entity\ServicePost;
use App\Entity\ServiceReview;
use App\Entity\ServiceTeamMember;
use App\Entity\ServiceWork;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Зв'язки між записами, які описує пак (app.relations), без нових колонок і коду:
 *
 *   app.relations:
 *       authors:                          # ключ зв'язку [a-z0-9_], до 40 символів
 *           from: post                    # звідки: item | post | category | page | work | member | review | district
 *           to: page                      # куди
 *           to_parent: member             # to: page — лише сторінки з цим батьком (slug_uk; можна списком [a, b])
 *           to_category: [vehicles]       # to: item — лише послуги цих розділів (slug_uk)
 *           to_city: [kyiv]               # to: district — лише райони цих міст (slug)
 *           from_parent: case             # from: page — зв'язок є лише в сторінок з цим батьком (slug_uk; можна списком)
 *           multiple: true                # false = одне значення
 *           ordered: true                 # порядок вибору зберігається (інакше — за ід)
 *           primary: false                # true = перший у списку основний (related_primary), адресу й крихти сам не змінює; потребує multiple
 *           label: { uk: Автори, ru: Авторы, en: Authors }
 *           reverse: { key: author_posts, label: { uk: Публікації автора } }   # читання з протилежного боку
 *                                           # editable: true — зв'язок обирають і з боку цілі (двосторонній)
 *
 * Шаблони: related(entity, key) — записи мовою сторінки (RelationManager), зворотний бік — за reverse.key.
 * Адмінка: вкладка «Зв'язки» (RelationsType). Seed і API: relations: {ключ: [slug_uk…]}. Таблиця — service_relation.
 */
final class Relations
{
    /** Типи записів, що можуть стояти по обидва боки зв'язку */
    public const TYPES = [
        'item' => ServiceItem::class,
        'post' => ServicePost::class,
        'category' => ServiceCategory::class,
        'page' => ServicePage::class,
        'work' => ServiceWork::class,
        'member' => ServiceTeamMember::class,
        'review' => ServiceReview::class,
        'district' => ServiceDistrict::class,
    ];

    public const KEY_PATTERN = '/^[a-z0-9_]{1,40}$/';

    /** @var array<string, array{key: string, from: string, from_parent: list<string>, to: string, to_parent: list<string>, to_category: list<string>, to_city: list<string>, multiple: bool, ordered: bool, primary: bool, label: array<string, string>, reverse: ?array{key: string, label: array<string, string>, editable: bool}}> */
    private readonly array $defs;

    /** @var array<string, string> зворотний ключ → прямий ключ */
    private readonly array $reverseKeys;

    /** @param array<string, mixed> $config app.relations */
    public function __construct(
        #[Autowire('%app.relations%')]
        array $config = [],
    ) {
        $defs = [];
        $reverseKeys = [];
        foreach ($config as $key => $def) {
            $key = (string) $key;
            $where = sprintf('app.relations.%s', $key);
            if (!preg_match(self::KEY_PATTERN, $key)) {
                throw new \InvalidArgumentException(sprintf('app.relations: ключ «%s» — лише [a-z0-9_], до 40 символів.', $key));
            }
            $def = (array) $def;
            $from = (string) ($def['from'] ?? '');
            $to = (string) ($def['to'] ?? '');
            foreach (['from' => $from, 'to' => $to] as $side => $type) {
                if (!isset(self::TYPES[$type])) {
                    throw new \InvalidArgumentException(sprintf('%s.%s: «%s» — очікується %s.', $where, $side, $type, implode(' | ', array_keys(self::TYPES))));
                }
            }
            $fromParent = self::slugList($def['from_parent'] ?? null);
            $toParent = self::slugList($def['to_parent'] ?? null);
            $toCategory = array_values(array_map('strval', (array) ($def['to_category'] ?? [])));
            if ($fromParent !== [] && $from !== 'page') {
                throw new \InvalidArgumentException(sprintf('%s.from_parent: лише для from: page.', $where));
            }
            if ($toParent !== [] && $to !== 'page') {
                throw new \InvalidArgumentException(sprintf('%s.to_parent: лише для to: page.', $where));
            }
            if ($toCategory !== [] && $to !== 'item') {
                throw new \InvalidArgumentException(sprintf('%s.to_category: лише для to: item.', $where));
            }
            $toCity = $def['to_city'] ?? [];
            if (!\is_array($toCity) || !array_is_list($toCity)) {
                throw new \InvalidArgumentException(sprintf('%s.to_city: очікується список слагів міст, наприклад [kyiv].', $where));
            }
            foreach ($toCity as $slug) {
                if (!\is_string($slug) || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug)) {
                    throw new \InvalidArgumentException(sprintf('%s.to_city: слаги міст мають складатися з малих латинських літер, цифр і дефісів.', $where));
                }
            }
            if ($toCity !== [] && $to !== 'district') {
                throw new \InvalidArgumentException(sprintf('%s.to_city: лише для to: district.', $where));
            }
            $multiple = (bool) ($def['multiple'] ?? true);
            $primary = (bool) ($def['primary'] ?? false);
            if ($primary && !$multiple) {
                throw new \InvalidArgumentException(sprintf('%s.primary: потребує multiple: true.', $where));
            }
            $reverse = null;
            if (isset($def['reverse'])) {
                $rev = (array) $def['reverse'];
                $revKey = (string) ($rev['key'] ?? '');
                if (!preg_match(self::KEY_PATTERN, $revKey)) {
                    throw new \InvalidArgumentException(sprintf('%s.reverse.key: «%s» — лише [a-z0-9_], до 40 символів.', $where, $revKey));
                }
                if (isset($config[$revKey]) || isset($reverseKeys[$revKey])) {
                    throw new \InvalidArgumentException(sprintf('%s.reverse.key: «%s» уже є ключем іншого зв\'язку.', $where, $revKey));
                }
                $reverseKeys[$revKey] = $key;
                $editable = $rev['editable'] ?? false;
                if (!\is_bool($editable)) {
                    throw new \InvalidArgumentException(sprintf('%s.reverse.editable: лише true або false.', $where));
                }
                $reverse = ['key' => $revKey, 'label' => self::label((array) ($rev['label'] ?? []), $revKey), 'editable' => $editable];
            }
            $defs[$key] = [
                'key' => $key,
                'from' => $from,
                'from_parent' => $fromParent,
                'to' => $to,
                'to_parent' => $toParent,
                'to_category' => $toCategory,
                'to_city' => $toCity,
                'multiple' => $multiple,
                'ordered' => $primary || (bool) ($def['ordered'] ?? false),
                'primary' => $primary,
                'label' => self::label((array) ($def['label'] ?? []), $key),
                'reverse' => $reverse,
            ];
        }
        $this->defs = $defs;
        $this->reverseKeys = $reverseKeys;
    }

    /** Тип зв'язків для сутності: item | post | category | page | work | member | review; null — зв'язків не має. */
    public static function typeOf(object $entity): ?string
    {
        foreach (self::TYPES as $type => $class) {
            if ($entity instanceof $class) {
                return $type;
            }
        }

        return null;
    }

    public function isEmpty(): bool
    {
        return $this->defs === [];
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_map('strval', [...array_keys($this->defs), ...array_keys($this->reverseKeys)]);
    }

    /** Опис прямого зв'язку за ключем; null — такого нема (зворотний ключ тут не шукається, див. resolve()). */
    public function get(string $key): ?array
    {
        return $this->defs[$key] ?? null;
    }

    /**
     * Ключ → опис і напрям: прямий (forward) або зворотний (reverse) за reverse.key.
     *
     * @return array{def: array, reverse: bool}|null
     */
    public function resolve(string $key): ?array
    {
        if (isset($this->defs[$key])) {
            return ['def' => $this->defs[$key], 'reverse' => false];
        }
        if (isset($this->reverseKeys[$key])) {
            return ['def' => $this->defs[$this->reverseKeys[$key]], 'reverse' => true];
        }

        return null;
    }

    /**
     * Прямі зв'язки типу запису (вкладка «Зв'язки», можна редагувати); для сторінки — з урахуванням from_parent.
     *
     * @return list<array>
     */
    public function forward(string $type, ?string $parentSlug = null): array
    {
        $out = [];
        foreach ($this->defs as $def) {
            if ($def['from'] === $type && ($def['from_parent'] === [] || \in_array($parentSlug, $def['from_parent'], true))) {
                $out[] = $def;
            }
        }

        return $out;
    }

    /**
     * Зворотні зв'язки типу запису: ті, що ведуть до цього типу й мають reverse (у формі — лише reverse.editable).
     *
     * @return list<array>
     */
    public function reverse(string $type): array
    {
        $out = [];
        foreach ($this->defs as $def) {
            if ($def['to'] === $type && $def['reverse'] !== null) {
                $out[] = $def;
            }
        }

        return $out;
    }

    /** Підпис запису для вибору в адмінці: назва (title/name/автор відгуку) або #id. */
    public static function recordLabel(object $entity): string
    {
        if ($entity instanceof ServiceDistrict) {
            $city = $entity->getCity();
            $name = $entity->getNameUk() ?: ($entity->getNameEn() ?: ($entity->getNameEs() ?: $entity->getSlugUk()));

            return $city === null ? $name : sprintf('%s (%s)', $name, $city->getNameNomUk() ?: $city->getSlug());
        }
        foreach (['getTitleUk', 'getNameUk', 'getAuthorUk'] as $getter) {
            if (method_exists($entity, $getter)) {
                $value = trim((string) $entity->{$getter}());
                if ($value !== '') {
                    return $value;
                }
            }
        }

        return '#' . (method_exists($entity, 'getId') ? (string) $entity->getId() : '?');
    }

    /** @param array<string, mixed> $label */
    private static function label(array $label, string $fallback): array
    {
        return [
            'uk' => (string) ($label['uk'] ?? $fallback),
            'ru' => (string) ($label['ru'] ?? $label['uk'] ?? $fallback),
            'en' => (string) ($label['en'] ?? $fallback),
            'es' => (string) ($label['es'] ?? $label['en'] ?? $fallback),
        ];
    }

    /** Slug-и батьків: один рядок чи список; порожнє — без обмеження. @return list<string> */
    private static function slugList(mixed $value): array
    {
        $out = [];
        foreach (\is_array($value) ? $value : [$value] as $slug) {
            if (!\is_scalar($slug) && $slug !== null) {
                throw new \InvalidArgumentException('app.relations: from_parent / to_parent — slug_uk або список slug_uk.');
            }
            $slug = trim((string) $slug);
            if ($slug !== '') {
                $out[] = $slug;
            }
        }

        return $out;
    }
}

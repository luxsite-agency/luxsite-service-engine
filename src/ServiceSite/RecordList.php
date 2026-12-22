<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

use App\Entity\ServiceCity;
use App\Entity\ServiceSite;
use App\EventSubscriber\ServiceHostSubscriber;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Twig record_list(type, options, locale): список записів поточного сайту з тими самими правилами видимості, що й
 * наявні списки (репозиторії) та related(): активні (статті — опубліковані), доступні в місті запиту, є мовою сторінки.
 *
 * options:
 *   where:   {поле: значення | [значення]} — поле сутності (title, section, category, parent…; зв'язане — запис або ід)
 *            чи ключ app.custom_fields
 *   related: {ключ app.relations: запис} — лише записи, пов'язані з цим записом (як related(запис, ключ)); порядок зв'язку
 *   sort:    'поле' | '-поле' (спадання); без нього — порядок наявних списків або порядок зв'язку
 *   limit:   записів на сторінці (0 — усі); page: номер сторінки з 1
 *   exclude: запис або список записів, яких не показувати (поточний)
 */
final class RecordList
{
    private const TYPES = ['category', 'item', 'page', 'post', 'work', 'member', 'review'];
    private const ALL = 100000;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RequestStack $requests,
        private readonly SiteLocales $locales,
        private readonly CustomFields $fields,
        private readonly Relations $relations,
        private readonly RelationManager $relationManager,
        #[Autowire('%app.pages%')]
        private readonly bool $pagesEnabled = false,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{items: list<object>, total: int, page: int, pages: int}
     */
    public function find(string $type, array $options = [], ?string $locale = null): array
    {
        if (!\in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException(sprintf('record_list: тип «%s» — очікується %s.', $type, implode(' | ', self::TYPES)));
        }
        if (($unknown = array_diff(array_keys($options), ['where', 'related', 'sort', 'limit', 'page', 'exclude'])) !== []) {
            throw new \InvalidArgumentException(sprintf('record_list: невідомі параметри: %s.', implode(', ', $unknown)));
        }
        $locale ??= $this->locales->current();
        $records = $this->visible($type, $locale);

        foreach ((array) ($options['related'] ?? []) as $key => $owner) {
            $records = $this->linked($records, $type, (string) $key, $owner);
        }
        foreach ((array) ($options['where'] ?? []) as $field => $expected) {
            $wanted = array_map($this->comparable(...), \is_array($expected) ? $expected : [$expected]);
            $records = array_values(array_filter($records, function (object $r) use ($type, $field, $locale, $wanted): bool {
                $value = $this->value($r, $type, (string) $field, $locale);
                foreach (\is_array($value) ? $value : [$value] as $v) {
                    if (\in_array($this->comparable($v), $wanted, true)) {
                        return true;
                    }
                }

                return false;
            }));
        }
        if (isset($options['exclude'])) {
            $exclude = \is_array($options['exclude']) ? $options['exclude'] : [$options['exclude']];
            $exclude = array_map($this->comparable(...), $exclude);
            $records = array_values(array_filter($records, fn (object $r): bool => !\in_array($this->comparable($r), $exclude, true)));
        }
        $sort = (string) ($options['sort'] ?? '');
        if ($sort !== '') {
            $desc = str_starts_with($sort, '-');
            $field = ltrim($sort, '-');
            $values = [];
            foreach ($records as $r) {
                $values[spl_object_id($r)] = $this->value($r, $type, $field, $locale);
            }
            // абетка мови сторінки (і, є, ї на своїх місцях) і числа в рядках за значенням
            $collator = \extension_loaded('intl') ? new \Collator($locale) : null;
            $collator?->setAttribute(\Collator::NUMERIC_COLLATION, \Collator::ON);
            usort($records, static function (object $a, object $b) use ($values, $desc, $collator): int {
                $x = $values[spl_object_id($a)];
                $y = $values[spl_object_id($b)];
                $order = \is_string($x) && \is_string($y)
                    ? ($collator !== null ? (int) $collator->compare($x, $y) : strnatcasecmp($x, $y))
                    : $x <=> $y;

                return $desc ? -$order : $order;
            });
        }

        $total = \count($records);
        $limit = max(0, (int) ($options['limit'] ?? 0));
        // стеля: ?page= з адреси довжиною в 20 цифр інакше стає float і валить array_slice
        $page = min(100000, max(1, (int) ($options['page'] ?? 1)));
        if ($limit > 0) {
            $records = \array_slice($records, ($page - 1) * $limit, $limit);
        } elseif ($page > 1) {
            $records = [];
        }

        return ['items' => $records, 'total' => $total, 'page' => $page, 'pages' => $limit > 0 ? max(1, (int) ceil($total / $limit)) : 1];
    }

    /** @return list<object> */
    private function visible(string $type, string $locale): array
    {
        $request = $this->requests->getMainRequest();
        $site = $request?->attributes->get(ServiceHostSubscriber::ATTR_SITE);
        $city = $request?->attributes->get(ServiceHostSubscriber::ATTR_CITY);
        if (!$site instanceof ServiceSite || !$city instanceof ServiceCity) {
            return [];
        }
        $repo = $this->em->getRepository(Relations::TYPES[$type]);
        $records = match ($type) {
            'item' => array_values(array_filter($repo->findActiveBySite($site, $city, true), fn (object $i): bool => $this->locales->has($i->getCategory(), $locale))),
            'category' => $this->categories($repo->findActiveBySite($site), $locale),
            'page' => $this->pagesEnabled ? array_values(array_filter(
                $repo->findLiveBySite($site, $city),
                fn (object $p): bool => !\in_array($p->getSlugUk(), $this->fields->sharedPageSlugs(), true),
            )) : [],
            // стаття існує мовою — лише за умовою репозиторію (слаг і заголовок)
            'post' => $repo->findPublishedBySite($site, self::ALL, $locale),
            'work' => $repo->findForCity($city, self::ALL),
            'member' => $repo->findActiveByCity($city),
            'review' => $repo->findActiveByCity($city, self::ALL),
        };

        return $this->locales->only($records, $locale);
    }

    /**
     * Категорії, у яких є хоч одна послуга в цьому місті цією мовою (без неї сторінка категорії — 404).
     *
     * @param list<\App\Entity\ServiceCategory> $categories
     *
     * @return list<\App\Entity\ServiceCategory>
     */
    private function categories(array $categories, string $locale): array
    {
        $filled = [];
        foreach ($this->visible('item', $locale) as $item) {
            if ($item->getParent() === null) {
                $filled[$item->getCategory()->getId()] = true;
            }
        }

        return array_values(array_filter($categories, static fn (object $c): bool => isset($filled[$c->getId()])));
    }

    /**
     * @param list<object> $records
     *
     * @return list<object> пов'язані з $owner, у порядку зв'язку
     */
    private function linked(array $records, string $type, string $key, mixed $owner): array
    {
        $resolved = $this->relations->resolve($key);
        if ($resolved === null || $resolved['def'][$resolved['reverse'] ? 'from' : 'to'] !== $type) {
            throw new \InvalidArgumentException(sprintf('record_list: зв\'язок «%s» не веде до записів типу %s.', $key, $type));
        }
        $byId = [];
        foreach ($records as $r) {
            $byId[$r->getId()] = $r;
        }
        $out = [];
        foreach (\is_object($owner) ? $this->relationManager->ids($owner, $key) : [] as $id) {
            if (isset($byId[$id])) {
                $out[] = $byId[$id];
            }
        }

        return $out;
    }

    /** Значення поля сутності (мовне — мовою сторінки) або додаткового поля паку */
    private function value(object $record, string $type, string $field, string $locale): mixed
    {
        $meta = $this->em->getClassMetadata($record::class);
        if ($meta->hasField($field . 'Uk')) {
            return $record->loc($field, $locale);
        }
        if ($meta->hasField($field) || $meta->hasAssociation($field)) {
            return $meta->getFieldValue($record, $field);
        }
        if ($this->fields->definition($type, $field) === null) {
            throw new \InvalidArgumentException(sprintf('record_list: у записів типу %s нема поля «%s».', $type, $field));
        }

        return $this->fields->valueOf($record, $field, $locale);
    }

    /** Запис і його ід, true і 1, число й рядок порівнюються однаково; null лишається null */
    private function comparable(mixed $value): mixed
    {
        if (\is_object($value) && method_exists($value, 'getId')) {
            $value = $value->getId();
        }
        if (\is_bool($value)) {
            $value = (int) $value;
        }

        return \is_scalar($value) ? (string) $value : $value;
    }
}

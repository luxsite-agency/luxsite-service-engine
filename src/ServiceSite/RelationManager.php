<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

use App\Entity\ServiceDistrict;
use App\Entity\ServicePage;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Читання й запис зв'язків app.relations (таблиця service_relation, див. Relations). Запис іде через DBAL: таблиця
 * поліморфна, сутність ServiceRelation лише описує схему.
 *
 * Адмінка й API не пишуть зв'язок одразу: у нового запису ще нема id. Вони викликають stage(), а RelationsListener
 * записує підготовлене після flush (writePending) і чистить зв'язки видалених записів (forget).
 */
final class RelationManager
{
    /** @var \SplObjectStorage<object, array<string, list<int>>> */
    private \SplObjectStorage $pending;

    /** @var \SplObjectStorage<object, array<string, list<int>>> те саме з боку цілі: reverse.key → ід записів-джерел */
    private \SplObjectStorage $pendingReverse;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Relations $relations,
        private readonly SiteLocales $locales,
    ) {
        $this->pending = new \SplObjectStorage();
        $this->pendingReverse = new \SplObjectStorage();
    }

    public function relations(): Relations
    {
        return $this->relations;
    }

    /**
     * Ід пов'язаних записів: прямий ключ — те, що обрано на цьому записі (основний першим, далі за порядком);
     * зворотний (reverse.key) — записи, які вказують на цей.
     *
     * @return list<int>
     */
    public function ids(object $entity, string $key): array
    {
        $type = Relations::typeOf($entity);
        $id = method_exists($entity, 'getId') ? $entity->getId() : null;
        $resolved = $this->relations->resolve($key);
        if ($type === null || $id === null || $resolved === null) {
            return [];
        }
        $def = $resolved['def'];
        $conn = $this->em->getConnection();
        if (!$resolved['reverse']) {
            if ($def['from'] !== $type) {
                return [];
            }
            $rows = $conn->fetchFirstColumn(
                'SELECT to_id FROM service_relation WHERE from_type = ? AND from_id = ? AND rel_key = ? ORDER BY is_primary DESC, position, id',
                [$type, $id, $key],
            );
        } else {
            if ($def['to'] !== $type) {
                return [];
            }
            $rows = $conn->fetchFirstColumn(
                'SELECT from_id FROM service_relation WHERE to_type = ? AND to_id = ? AND rel_key = ? ORDER BY position, id',
                [$type, $id, $def['key']],
            );
        }

        return array_map('intval', $rows);
    }

    /**
     * Пов'язані записи для шаблону: активні й ті, що є мовою сторінки (SiteLocales::only), у порядку зв'язку.
     *
     * @return list<object>
     */
    public function related(object $entity, string $key, ?string $locale = null): array
    {
        $active = array_values(array_filter($this->all($entity, $key), static fn (object $r): bool => !method_exists($r, 'isActive') || $r->isActive()));

        $locale ??= $this->locales->current();
        if (\in_array($locale, SiteLocales::OWN_CONTENT, true)) {
            $active = array_values(array_filter($active, static fn (object $r): bool => !$r instanceof ServiceDistrict
                || trim((string) $r->locRaw('name', $locale)) !== ''));
        }

        return $this->locales->only($active, $locale);
    }

    /**
     * Усі пов'язані записи без фільтра активності й мови (адмінка), у порядку зв'язку; ід, яких уже нема, пропускаються.
     *
     * @return list<object>
     */
    public function all(object $entity, string $key): array
    {
        $resolved = $this->relations->resolve($key);
        $ids = $this->ids($entity, $key);
        if ($resolved === null || $ids === []) {
            return [];
        }
        $type = $resolved['reverse'] ? $resolved['def']['from'] : $resolved['def']['to'];
        $found = [];
        foreach ($this->em->getRepository(Relations::TYPES[$type])->findBy(['id' => $ids]) as $record) {
            $found[$record->getId()] = $record;
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($found[$id])) {
                $ordered[] = $found[$id];
            }
        }

        return $ordered;
    }

    /** Основний запис зв'язку (primary: true — перший у списку), мовою сторінки; null — нема. */
    public function primary(object $entity, string $key, ?string $locale = null): ?object
    {
        return $this->related($entity, $key, $locale)[0] ?? null;
    }

    /**
     * Підготувати зв'язок запису до запису після flush. Перевіряє ключ і цілі зараз (помилка — до збереження запису).
     *
     * @param list<int|string> $ids
     */
    public function stage(object $entity, string $key, array $ids): void
    {
        $def = $this->forwardDef($entity, $key);
        $staged = isset($this->pending[$entity]) ? $this->pending[$entity] : [];
        $staged[$key] = $this->normalize($def, $ids, $entity);
        $this->pending[$entity] = $staged;
    }

    /** Те саме для слагів (seed, API): цілі шукаються за slug_uk у межах сайту запису. */
    public function stageSlugs(object $entity, string $key, array $slugs): void
    {
        $def = $this->forwardDef($entity, $key);
        $this->stage($entity, $key, $this->idsBySlugs($def, $slugs, $entity));
    }

    /** Записати зв'язок одразу (запис уже має id). */
    public function set(object $entity, string $key, array $ids): void
    {
        $def = $this->forwardDef($entity, $key);
        $this->write($entity, $def, $this->normalize($def, $ids, $entity));
    }

    /** Записати все, що підготовлено stage(); викликає RelationsListener після flush. */
    public function writePending(): void
    {
        $done = [];
        foreach ($this->pending as $entity) {
            foreach ($this->pending[$entity] as $key => $ids) {
                if (method_exists($entity, 'getId') && $entity->getId() !== null) {
                    $this->write($entity, $this->relations->get($key), $ids);
                }
            }
            $done[] = $entity;
        }
        foreach ($done as $entity) {
            unset($this->pending[$entity]);
        }

        $done = [];
        foreach ($this->pendingReverse as $entity) {
            foreach ($this->pendingReverse[$entity] as $key => $ids) {
                if (method_exists($entity, 'getId') && $entity->getId() !== null) {
                    $this->writeReverse($entity, $key, $ids);
                }
            }
            $done[] = $entity;
        }
        foreach ($done as $entity) {
            unset($this->pendingReverse[$entity]);
        }
    }

    /**
     * Зворотні зв'язки, які можна обирати на цьому записі (reverse.editable): запис збережений і підходить як ціль.
     *
     * @return list<array>
     */
    public function editableReverse(object $entity): array
    {
        $type = Relations::typeOf($entity);
        if ($type === null || !method_exists($entity, 'getId') || $entity->getId() === null) {
            return [];
        }

        return array_values(array_filter(
            $this->relations->reverse($type),
            fn (array $def): bool => $def['reverse']['editable'] && $this->matchesTarget($def, $entity),
        ));
    }

    /**
     * Записи-джерела, які можна обрати з боку цілі: ті, у чиїй формі є цей зв'язок і ця ціль.
     *
     * @return array<string, int> підпис → ід
     */
    public function sourceChoices(array $def, object $target): array
    {
        $out = [];
        foreach ($this->em->getRepository(Relations::TYPES[$def['from']])->findAll() as $record) {
            if (!$this->matchesSource($def, $record, $target)) {
                continue;
            }
            $label = Relations::recordLabel($record);
            if (isset($out[$label])) {
                $label .= ' #' . $record->getId();
            }
            $out[$label] = (int) $record->getId();
        }
        ksort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }

    /**
     * Підготувати зв'язки, обрані з боку цілі, до запису після flush.
     *
     * @param list<int|string> $ids ід записів-джерел
     */
    public function stageReverse(object $entity, string $reverseKey, array $ids): void
    {
        $def = null;
        foreach ($this->editableReverse($entity) as $candidate) {
            if ($candidate['reverse']['key'] === $reverseKey) {
                $def = $candidate;
            }
        }
        if ($def === null) {
            throw new \InvalidArgumentException(sprintf('Зв\'язок «%s» з цього боку не редагується.', $reverseKey));
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        $allowed = [...array_values($this->sourceChoices($def, $entity)), ...$this->ids($entity, $reverseKey)];
        foreach ($ids as $id) {
            if (!\in_array($id, $allowed, true)) {
                throw new \InvalidArgumentException(sprintf('Зв\'язок «%s»: %s з id %d не підходить.', $def['key'], $def['from'], $id));
            }
        }
        $staged = isset($this->pendingReverse[$entity]) ? $this->pendingReverse[$entity] : [];
        $staged[$reverseKey] = $ids;
        $this->pendingReverse[$entity] = $staged;
    }

    /**
     * Змінюються лише додані й прибрані джерела: у решти список і порядок лишаються. Доданий запис стає в кінець списку
     * джерела (основний не зміщується), при multiple: false — замінює попереднє значення.
     *
     * @param list<int> $sourceIds
     */
    private function writeReverse(object $target, string $reverseKey, array $sourceIds): void
    {
        $def = $this->relations->resolve($reverseKey)['def'];
        $targetId = (int) $target->getId();
        $current = $this->ids($target, $reverseKey);
        $changed = [...array_diff($sourceIds, $current), ...array_diff($current, $sourceIds)];
        if ($changed === []) {
            return;
        }
        foreach ($this->em->getRepository(Relations::TYPES[$def['from']])->findBy(['id' => $changed]) as $source) {
            $list = array_values(array_diff($this->ids($source, $def['key']), [$targetId]));
            if (\in_array((int) $source->getId(), $sourceIds, true)) {
                $list = $def['multiple'] ? [...$list, $targetId] : [$targetId];
            }
            if (!$def['ordered']) {
                sort($list);
            }
            $this->write($source, $def, $list);
        }
    }

    private function matchesSource(array $def, object $source, object $target): bool
    {
        if ($source === $target || !$this->matchesTarget($def, $target, $source)) {
            return false;
        }

        return $def['from_parent'] === [] || ($source instanceof ServicePage
            && \in_array($source->getParent()?->getSlugUk(), $def['from_parent'], true));
    }

    /** Прибрати всі зв'язки запису (видалений запис — з обох боків). */
    public function forget(string $type, int $id): void
    {
        $this->em->getConnection()->executeStatement(
            'DELETE FROM service_relation WHERE (from_type = ? AND from_id = ?) OR (to_type = ? AND to_id = ?)',
            [$type, $id, $type, $id],
        );
    }

    /**
     * Записи, які можна вибрати для зв'язку в адмінці: без самого запису, з фільтрами to_parent / to_category / to_city.
     *
     * @return array<string, int> підпис → ід
     */
    public function choices(array $def, ?object $self = null): array
    {
        $out = [];
        foreach ($this->em->getRepository(Relations::TYPES[$def['to']])->findAll() as $record) {
            if ($record === $self || !$this->matchesTarget($def, $record, $self)) {
                continue;
            }
            $label = Relations::recordLabel($record);
            if (isset($out[$label])) {
                $label .= ' #' . $record->getId();
            }
            $out[$label] = (int) $record->getId();
        }
        ksort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }

    /**
     * Ід за slug_uk: у межах сайту запису (інший сайт — не знайдено), з фільтрами зв'язку; не знайдено чи неоднозначно — помилка (seed/API).
     *
     * @return list<int>
     */
    public function idsBySlugs(array $def, array $slugs, ?object $from = null): array
    {
        $class = Relations::TYPES[$def['to']];
        if (!$this->em->getClassMetadata($class)->hasField('slugUk')) {
            throw new \InvalidArgumentException(sprintf('Зв\'язок «%s»: записи типу %s не мають slug, їх вказують ід (relations: ідентифікатори).', $def['key'], $def['to']));
        }
        $ids = [];
        foreach ($slugs as $slug) {
            $slug = trim((string) $slug);
            $candidates = array_values(array_filter(
                $this->em->getRepository($class)->findBy(['slugUk' => $slug]),
                fn (object $r): bool => $this->matchesTarget($def, $r, $from),
            ));
            if ($candidates === []) {
                throw new \InvalidArgumentException(sprintf('Зв\'язок «%s»: %s «%s» не знайдено (або не підходить за to_parent / to_category / to_city).', $def['key'], $def['to'], $slug));
            }
            if (\count($candidates) > 1) {
                $where = 'кілька записів з таким slug_uk';
                if ($def['to'] === 'district') {
                    $cities = array_map(static fn (ServiceDistrict $district): string => $district->getCity()->getSlug(), $candidates);
                    sort($cities);
                    $where = 'міста: ' . implode(', ', $cities);
                }
                throw new \InvalidArgumentException(sprintf('Зв\'язок «%s»: %s «%s» неоднозначний (%s).', $def['key'], $def['to'], $slug, $where));
            }
            $ids[] = (int) $candidates[0]->getId();
        }

        return $ids;
    }

    private function forwardDef(object $entity, string $key): array
    {
        $type = Relations::typeOf($entity);
        $def = $this->relations->get($key);
        if ($def === null) {
            $resolved = $this->relations->resolve($key);
            throw new \InvalidArgumentException($resolved !== null
                ? sprintf('«%s» — зворотний ключ зв\'язку «%s»: він лише читається, записуйте зв\'язок з боку «%s».', $key, $resolved['def']['key'], $resolved['def']['from'])
                : sprintf('Зв\'язок «%s» не описано в app.relations.', $key));
        }
        if ($def['from'] !== $type) {
            throw new \InvalidArgumentException(sprintf('Зв\'язок «%s» іде від %s, а не від %s.', $key, $def['from'], $type ?? 'цього запису'));
        }

        return $def;
    }

    /**
     * Ід цілей: цілі числа без дублів, одне значення для multiple: false, порядок за id для ordered: false;
     * кожна ціль існує й підходить за to_parent / to_category / to_city.
     *
     * @param list<int|string> $ids
     *
     * @return list<int>
     */
    private function normalize(array $def, array $ids, object $entity): array
    {
        $clean = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0 && !\in_array($id, $clean, true)) {
                $clean[] = $id;
            }
        }
        if (!$def['multiple']) {
            $clean = \array_slice($clean, 0, 1);
        }
        if (!$def['ordered']) {
            sort($clean);
        }
        if ($clean === []) {
            return [];
        }
        $found = [];
        foreach ($this->em->getRepository(Relations::TYPES[$def['to']])->findBy(['id' => $clean]) as $record) {
            $found[$record->getId()] = $record;
        }
        foreach ($clean as $id) {
            if (!isset($found[$id])) {
                throw new \InvalidArgumentException(sprintf('Зв\'язок «%s»: %s з id %d не існує.', $def['key'], $def['to'], $id));
            }
            if ($found[$id] === $entity || !$this->matchesTarget($def, $found[$id], $entity)) {
                throw new \InvalidArgumentException(sprintf('Зв\'язок «%s»: %s з id %d не підходить (сам на себе, з іншого сайту або не за to_parent / to_category / to_city).', $def['key'], $def['to'], $id));
            }
        }

        return $clean;
    }

    /** Сайт запису (бренд): свій або через місто (район, відгук). null — запис без сайту, обмеження не діє. */
    private static function siteOf(object $record): ?object
    {
        if (method_exists($record, 'getSite')) {
            return $record->getSite();
        }

        return method_exists($record, 'getCity') ? $record->getCity()?->getSite() : null;
    }

    /** Ціль підходить: з того ж сайту, що й $from (зв'язки між брендами заборонені), і за to_parent / to_category / to_city. */
    private function matchesTarget(array $def, object $record, ?object $from = null): bool
    {
        $fromSite = $from !== null ? self::siteOf($from) : null;
        $toSite = self::siteOf($record);
        if ($fromSite !== null && $toSite !== null && $fromSite->getId() !== $toSite->getId()) {
            return false;
        }
        if ($def['to_parent'] !== []) {
            $parent = method_exists($record, 'getParent') ? $record->getParent() : null;
            if ($parent === null || !\in_array($parent->getSlugUk(), $def['to_parent'], true)) {
                return false;
            }
        }
        if ($def['to_category'] !== []) {
            $category = method_exists($record, 'getCategory') ? $record->getCategory() : null;
            if ($category === null || !\in_array($category->getSlugUk(), $def['to_category'], true)) {
                return false;
            }
        }

        return $def['to_city'] === [] || ($record instanceof ServiceDistrict
            && \in_array($record->getCity()?->getSlug(), $def['to_city'], true));
    }

    /** @param list<int> $ids */
    private function write(object $entity, array $def, array $ids): void
    {
        $type = Relations::typeOf($entity);
        $fromId = (int) $entity->getId();
        $conn = $this->em->getConnection();
        $conn->beginTransaction();
        try {
            $conn->executeStatement('DELETE FROM service_relation WHERE from_type = ? AND from_id = ? AND rel_key = ?', [$type, $fromId, $def['key']]);
            foreach ($ids as $position => $toId) {
                $conn->insert('service_relation', [
                    'from_type' => $type,
                    'from_id' => $fromId,
                    'rel_key' => $def['key'],
                    'to_type' => $def['to'],
                    'to_id' => $toId,
                    'position' => $position,
                    'is_primary' => (int) ($def['primary'] && $position === 0),
                ]);
            }
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }
    }
}

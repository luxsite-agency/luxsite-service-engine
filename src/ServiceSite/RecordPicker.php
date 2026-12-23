<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

use App\Entity\ServiceCity;
use App\Entity\ServiceDistrict;
use App\Entity\ServiceReview;
use App\Entity\ServiceSite;
use App\Entity\ServiceTeamMember;
use App\EventSubscriber\ServiceHostSubscriber;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Provider\AdminContextProviderInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Поле типу records (app.custom_fields): записи, які редактор обрав прямо в блоці. У extra лежать ід у порядку вибору
 * ({data: ["3", "7"]}), custom_field() віддає посилання "<тип>:<ід>", а Twig records() — самі записи. Типи — як у
 * Relations::TYPES. Лише записи того самого сайту; на міському хості — лише цього міста й без міста.
 */
final class RecordPicker
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CustomFields $fields,
        private readonly SiteLocales $locales,
        private readonly ?RequestStack $requests = null,
        private readonly ?AdminContextProviderInterface $admin = null,
    ) {
    }

    /**
     * Список вибору в адмінці: записи типу того сайту, що й редагований запис. Вимкнені теж є (з позначкою), інакше
     * збереження форми мовчки прибрало б їх із вибору.
     *
     * @return array<string, string> підпис → ід
     */
    public function choices(string $of): array
    {
        $owner = $this->admin?->getContext()?->getEntity()?->getInstance();
        $site = \is_object($owner) ? $this->fields->siteOf($owner) : null;
        $out = [];
        foreach ($this->em->getRepository(Relations::TYPES[$of])->findAll() as $record) {
            if ($record === $owner || ($site !== null && !$this->onSite($record, $site))) {
                continue;
            }
            $label = Relations::recordLabel($record);
            if ($record instanceof ServiceTeamMember) {
                $label .= implode('', array_map(static fn (string $p): string => ' · ' . $p, array_filter([
                    (string) $record->getRoleUk(), (string) $record->getCity()?->getNameNomUk(),
                ])));
            }
            if (method_exists($record, 'isActive') && !$record->isActive()) {
                $label .= ' (вимкнений)';
            }
            if (isset($out[$label])) {
                $label .= ' #' . $record->getId();
            }
            $out[$label] = (string) $record->getId();
        }
        ksort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }

    /**
     * Значення поля records → записи в обраному порядку для сторінки: активні, того ж сайту, що й запит, і ті, що є
     * мовою сторінки (як related()).
     *
     * @return list<object>
     */
    public function records(mixed $value, ?string $locale = null): array
    {
        $refs = [];
        foreach (\is_array($value) ? $value : [] as $ref) {
            if (\is_string($ref) && preg_match('/^([a-z]+):(\d+)$/D', $ref, $m) === 1 && isset(Relations::TYPES[$m[1]])) {
                $refs[] = [$m[1], (int) $m[2]];
            }
        }
        if ($refs === []) {
            return [];
        }
        $ids = [];
        foreach ($refs as [$type, $id]) {
            $ids[$type][] = $id;
        }
        $found = [];
        foreach ($ids as $type => $list) {
            foreach ($this->em->getRepository(Relations::TYPES[$type])->findBy(['id' => $list]) as $record) {
                $found[$type][$record->getId()] = $record;
            }
        }
        $request = $this->requests?->getMainRequest();
        $site = $request?->attributes->get(ServiceHostSubscriber::ATTR_SITE);
        $city = $request?->attributes->get(ServiceHostSubscriber::ATTR_CITY);
        $locale ??= $this->locales->current();
        $out = [];
        foreach ($refs as [$type, $id]) {
            $record = $found[$type][$id] ?? null;
            if ($record === null || (method_exists($record, 'isActive') && !$record->isActive())
                // чернетка й запланована стаття на сайті не показується, як і в списках блогу
                || (method_exists($record, 'getPublishedAt') && ($record->getPublishedAt() === null || $record->getPublishedAt() > new \DateTimeImmutable()))
                || ($site instanceof ServiceSite && !$this->onSite($record, $site))
                || ($city instanceof ServiceCity && !$this->inCity($record, $city))
                || ($record instanceof ServiceDistrict && \in_array($locale, SiteLocales::OWN_CONTENT, true) && trim((string) $record->locRaw('name', $locale)) === '')) {
                continue;
            }
            $out[] = $record;
        }

        return $this->locales->only($out, $locale);
    }

    /**
     * Ід за slug_uk для seed; команду без слага можна назвати іменем (name_uk), відгук — автором (author_uk).
     */
    public function idBySlug(string $of, string $slug, ?ServiceSite $site): string
    {
        $class = Relations::TYPES[$of];
        $meta = $this->em->getClassMetadata($class);
        $candidates = [];
        foreach (['slugUk', 'member' === $of ? 'nameUk' : null, $class === ServiceReview::class ? 'authorUk' : null] as $field) {
            if ($field === null || !$meta->hasField($field) || $candidates !== []) {
                continue;
            }
            $candidates = array_values(array_filter(
                $this->em->getRepository($class)->findBy([$field => $slug]),
                fn (object $r): bool => $site === null || $this->onSite($r, $site),
            ));
        }
        if (\count($candidates) !== 1) {
            throw new \InvalidArgumentException(sprintf('records: %s «%s» %s.', $of, $slug, $candidates === [] ? 'не знайдено' : 'неоднозначний (кілька записів)'));
        }

        return (string) $candidates[0]->getId();
    }

    /** Люди, кейси й відгуки іншого міста на міському хості не показуються; запис без міста — усюди. */
    private function inCity(object $record, ServiceCity $city): bool
    {
        $own = !$record instanceof ServiceDistrict && method_exists($record, 'getCity') ? $record->getCity() : null;

        return $own === null || $own->getId() === $city->getId();
    }

    /** Запис без власного сайту (кейс без міста) належить кожному. */
    private function onSite(object $record, ServiceSite $site): bool
    {
        $own = method_exists($record, 'getSite') ? $record->getSite() : (method_exists($record, 'getCity') ? $record->getCity()?->getSite() : null);

        return $own === null || $own->getId() === $site->getId();
    }
}

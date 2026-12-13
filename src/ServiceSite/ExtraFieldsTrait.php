<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Додаткові поля запису (рішення власника 13.10.2026): набір полів задає пак (app.custom_fields — див. CustomFields),
 * значення живуть тут, у JSON-колонці extra: {"<ключ>": {"uk": "…", "ru": "…"}}. Нове поле = рядок у паку, без міграцій.
 * Порожнє ru = українське значення (як loc()).
 */
trait ExtraFieldsTrait
{
    /** @var array<string, array<string, mixed>>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $extra = null;

    /** @return array<string, array<string, mixed>>|null */
    public function getExtra(): ?array
    {
        return $this->extra;
    }

    /**
     * Вузол — {мова: текст} або {data: значення|структура} (ExtraTree): порожнє прибирається на будь-якій глибині.
     *
     * @param array<string, array<string, mixed>>|null $extra
     */
    public function setExtra(?array $extra): self
    {
        $clean = [];
        foreach ((array) $extra as $key => $node) {
            if (!\is_array($node)) {
                continue;
            }
            $node = ExtraTree::clean($node);
            if ($node !== null) {
                $clean[(string) $key] = $node;
            }
        }
        $this->extra = $clean === [] ? null : $clean;

        return $this;
    }

    /** Текст поля мовою сторінки (ru → uk, якщо ru порожнє; en, es — без фолбеку); null = не заповнено або поле не текстове. */
    public function extraValue(string $key, string $locale): ?string
    {
        $vals = $this->extra[$key] ?? null;
        if (!\is_array($vals) || \array_key_exists('data', $vals)) {
            return null;
        }

        return ExtraTree::pick($vals, $locale);
    }

    /** Значення будь-якого поля для шаблону: рядок, список чи вкладена мапа (select, link, list, group…); null = не заповнено. */
    public function extraData(string $key, string $locale): mixed
    {
        return ExtraTree::resolveNode($this->extra[$key] ?? null, $locale);
    }
}

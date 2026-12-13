<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Зв'язок між двома записами за описом пака (app.relations): «стаття → автор», «кейс → послуги», «стаття → рубрики».
 * Один рядок — одна пара. Таблиця поліморфна (тип + id замість зовнішніх ключів), тому порядок, основний запис і чистку
 * при видаленні сутності веде App\ServiceSite\RelationManager (запис — через DBAL), а не Doctrine. Сутність потрібна
 * лише для схеми БД. Зв'язок не мовний: мовою сторінки його фільтрує читання (related()).
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'service_relation')]
#[ORM\UniqueConstraint(name: 'uniq_service_relation', columns: ['from_type', 'from_id', 'rel_key', 'to_type', 'to_id'])]
#[ORM\Index(name: 'idx_service_relation_to', columns: ['to_type', 'to_id', 'rel_key'])]
class ServiceRelation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** item | post | category | page | work | member | review */
    #[ORM\Column(length: 16)]
    private string $fromType = '';

    #[ORM\Column]
    private int $fromId = 0;

    /** Ключ зв'язку з app.relations ([a-z0-9_]); колонка не `key`: це зарезервоване слово MySQL */
    #[ORM\Column(name: 'rel_key', length: 40)]
    private string $key = '';

    #[ORM\Column(length: 16)]
    private string $toType = '';

    #[ORM\Column]
    private int $toId = 0;

    /** Порядок у списку зв'язку (0 — перший) */
    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
    private int $position = 0;

    /** Основний зі списку (relation.primary: true; рубрика статті, що йде в адресу) */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $isPrimary = false;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getFromType(): string
    {
        return $this->fromType;
    }

    public function getFromId(): int
    {
        return $this->fromId;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getToType(): string
    {
        return $this->toType;
    }

    public function getToId(): int
    {
        return $this->toId;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function isPrimary(): bool
    {
        return $this->isPrimary;
    }
}

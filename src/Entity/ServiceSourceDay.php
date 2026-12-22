<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ServiceSourceDayRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Облік джерел (app.source_stats): переходи за день (часовий пояс сайту), видом, джерелом і сторінкою.
 * kind = ref (перехід з AI-чату, пошуку, іншого сайту, utm_source) або fetch (AI-асистент читає сторінку за запитом людини).
 * Без IP, user agent і параметрів запиту. Пише SourceStats (DBAL, лічильник за унікальним індексом); сутність — для адмінки.
 */
#[ORM\Entity(repositoryClass: ServiceSourceDayRepository::class, readOnly: true)]
#[ORM\Table(name: 'service_source_day')]
#[ORM\UniqueConstraint(name: 'uniq_service_source_day', columns: ['site_id', 'day', 'kind', 'source', 'path'])]
#[ORM\Index(name: 'idx_service_source_day_day', columns: ['site_id', 'day'])]
class ServiceSourceDay
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::BIGINT, options: ['unsigned' => true])]
    private int|string|null $id = null;

    #[ORM\ManyToOne(targetEntity: ServiceSite::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?ServiceSite $site = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $day;

    #[ORM\Column(length: 8)]
    private string $kind = '';

    #[ORM\Column(length: 64)]
    private string $source = '';

    #[ORM\Column(length: 191, options: ['collation' => 'utf8mb4_bin'])]
    private string $path = '';

    #[ORM\Column(options: ['unsigned' => true, 'default' => 1])]
    private int $hits = 1;

    public function __construct()
    {
        $this->day = new \DateTimeImmutable('today');
    }

    public function getId(): int|string|null
    {
        return $this->id;
    }

    public function getSite(): ?ServiceSite
    {
        return $this->site;
    }

    public function getDay(): \DateTimeImmutable
    {
        return $this->day;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getHits(): int
    {
        return $this->hits;
    }

    public function __toString(): string
    {
        return $this->source . ', ' . $this->day->format('d.m.Y');
    }
}

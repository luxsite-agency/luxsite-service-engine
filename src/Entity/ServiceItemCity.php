<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Entity;

use App\Doctrine\TimestampableInterface;
use App\Doctrine\TimestampsTrait;
use App\Repository\ServiceItemCityRepository;
use App\ServiceSite\LocalizedFieldsTrait;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Тексти послуги під конкретне місто.
 *
 * Сама послуга лежить на рівні сайту - одна на всі міста. Поки міста були
 * закриті від індексації, це не заважало, але після запуску Дніпра, Одеси й
 * Харкова однакові сторінки на чотирьох хостах стали дублями. Тут - переписані
 * версії тих самих текстів; порожнє поле означає «беремо з послуги».
 */
#[ORM\Entity(repositoryClass: ServiceItemCityRepository::class)]
#[ORM\Table(name: 'service_item_city')]
#[ORM\UniqueConstraint(name: 'uniq_item_city', columns: ['item_id', 'city_id'])]
#[ORM\Index(columns: ['item_id'], name: 'IDX_SIC_ITEM')]
#[ORM\Index(columns: ['city_id'], name: 'IDX_SIC_CITY')]
class ServiceItemCity implements TimestampableInterface
{
    use LocalizedFieldsTrait;
    // потрібні для lastmod у карті сайту: тексти під місто живуть саме тут
    use TimestampsTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ServiceItem::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?ServiceItem $item = null;

    #[ORM\ManyToOne(targetEntity: ServiceCity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?ServiceCity $city = null;

    /* Перевизначення під місто (10.2026, сайт із двома містами на різних хостах): назва (H1, крихти, JSON-LD), SEO-мета, другий/третій
       блоки тексту, назва вкладки; порожнє = з послуги. Меню й списки беруть назву з послуги. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $titleUk = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $titleEn = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $titleEs = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $titleRu = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $metaTitleUk = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $metaTitleEn = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $metaTitleEs = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $metaTitleRu = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $metaDescUk = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $metaDescEn = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $metaDescEs = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $metaDescRu = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $desc2Uk = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $desc2En = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $desc2Es = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $desc2Ru = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $desc3Uk = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $desc3En = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $desc3Es = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $desc3Ru = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $tabTitleUk = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $tabTitleEn = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $tabTitleEs = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $tabTitleRu = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $leadUk = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $leadEn = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $leadEs = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $leadRu = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $descUk = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $descEn = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $descEs = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $descRu = null;

    /** @var array<int, array{q: string, a: string}>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $faqUk = null;

    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $faqEn = null;

    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $faqEs = null;

    /** @var array<int, array{q: string, a: string}>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $faqRu = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getItem(): ?ServiceItem
    {
        return $this->item;
    }

    public function setItem(?ServiceItem $item): self
    {
        $this->item = $item;

        return $this;
    }

    public function getCity(): ?ServiceCity
    {
        return $this->city;
    }

    public function setCity(?ServiceCity $city): self
    {
        $this->city = $city;

        return $this;
    }

    public function getLeadUk(): ?string
    {
        return $this->leadUk;
    }

    public function setLeadUk(?string $leadUk): self
    {
        $this->leadUk = $leadUk;

        return $this;
    }

    public function getLeadRu(): ?string
    {
        return $this->leadRu;
    }

    public function setLeadRu(?string $leadRu): self
    {
        $this->leadRu = $leadRu;

        return $this;
    }

    public function getDescUk(): ?string
    {
        return $this->descUk;
    }

    public function setDescUk(?string $descUk): self
    {
        $this->descUk = $descUk;

        return $this;
    }

    public function getDescRu(): ?string
    {
        return $this->descRu;
    }

    public function setDescRu(?string $descRu): self
    {
        $this->descRu = $descRu;

        return $this;
    }

    /** @return array<int, array{q: string, a: string}>|null */
    public function getFaqUk(): ?array
    {
        return $this->faqUk;
    }

    public function setFaqUk(?array $faqUk): self
    {
        $this->faqUk = $faqUk;

        return $this;
    }

    /** @return array<int, array{q: string, a: string}>|null */
    public function getFaqRu(): ?array
    {
        return $this->faqRu;
    }

    public function setFaqRu(?array $faqRu): self
    {
        $this->faqRu = $faqRu;

        return $this;
    }

    public function __toString(): string
    {
        return ($this->item?->getTitleUk() ?? '?') . ' / ' . ($this->city?->name('uk') ?? '?');
    }

    public function getTitleUk(): ?string
    {
        return $this->titleUk;
    }

    public function setTitleUk(?string $titleUk): self
    {
        $this->titleUk = $titleUk;

        return $this;
    }

    public function getTitleRu(): ?string
    {
        return $this->titleRu;
    }

    public function setTitleRu(?string $titleRu): self
    {
        $this->titleRu = $titleRu;

        return $this;
    }

    public function getMetaTitleUk(): ?string
    {
        return $this->metaTitleUk;
    }

    public function setMetaTitleUk(?string $metaTitleUk): self
    {
        $this->metaTitleUk = $metaTitleUk;

        return $this;
    }

    public function getMetaTitleRu(): ?string
    {
        return $this->metaTitleRu;
    }

    public function setMetaTitleRu(?string $metaTitleRu): self
    {
        $this->metaTitleRu = $metaTitleRu;

        return $this;
    }

    public function getMetaDescUk(): ?string
    {
        return $this->metaDescUk;
    }

    public function setMetaDescUk(?string $metaDescUk): self
    {
        $this->metaDescUk = $metaDescUk;

        return $this;
    }

    public function getMetaDescRu(): ?string
    {
        return $this->metaDescRu;
    }

    public function setMetaDescRu(?string $metaDescRu): self
    {
        $this->metaDescRu = $metaDescRu;

        return $this;
    }

    public function getDesc2Uk(): ?string
    {
        return $this->desc2Uk;
    }

    public function setDesc2Uk(?string $desc2Uk): self
    {
        $this->desc2Uk = $desc2Uk;

        return $this;
    }

    public function getDesc2Ru(): ?string
    {
        return $this->desc2Ru;
    }

    public function setDesc2Ru(?string $desc2Ru): self
    {
        $this->desc2Ru = $desc2Ru;

        return $this;
    }

    public function getDesc3Uk(): ?string
    {
        return $this->desc3Uk;
    }

    public function setDesc3Uk(?string $desc3Uk): self
    {
        $this->desc3Uk = $desc3Uk;

        return $this;
    }

    public function getDesc3Ru(): ?string
    {
        return $this->desc3Ru;
    }

    public function setDesc3Ru(?string $desc3Ru): self
    {
        $this->desc3Ru = $desc3Ru;

        return $this;
    }

    public function getTabTitleUk(): ?string
    {
        return $this->tabTitleUk;
    }

    public function setTabTitleUk(?string $tabTitleUk): self
    {
        $this->tabTitleUk = $tabTitleUk;

        return $this;
    }

    public function getTabTitleRu(): ?string
    {
        return $this->tabTitleRu;
    }

    public function setTabTitleRu(?string $tabTitleRu): self
    {
        $this->tabTitleRu = $tabTitleRu;

        return $this;
    }

    public function getTitleEn(): ?string
    {
        return $this->titleEn;
    }

    public function getTitleEs(): ?string
    {
        return $this->titleEs;
    }

    public function setTitleEn(?string $titleEn): self
    {
        $this->titleEn = $titleEn;

        return $this;
    }

    public function setTitleEs(?string $titleEs): self
    {
        $this->titleEs = $titleEs;

        return $this;
    }

    public function getMetaTitleEn(): ?string
    {
        return $this->metaTitleEn;
    }

    public function getMetaTitleEs(): ?string
    {
        return $this->metaTitleEs;
    }

    public function setMetaTitleEn(?string $metaTitleEn): self
    {
        $this->metaTitleEn = $metaTitleEn;

        return $this;
    }

    public function setMetaTitleEs(?string $metaTitleEs): self
    {
        $this->metaTitleEs = $metaTitleEs;

        return $this;
    }

    public function getMetaDescEn(): ?string
    {
        return $this->metaDescEn;
    }

    public function getMetaDescEs(): ?string
    {
        return $this->metaDescEs;
    }

    public function setMetaDescEn(?string $metaDescEn): self
    {
        $this->metaDescEn = $metaDescEn;

        return $this;
    }

    public function setMetaDescEs(?string $metaDescEs): self
    {
        $this->metaDescEs = $metaDescEs;

        return $this;
    }

    public function getDesc2En(): ?string
    {
        return $this->desc2En;
    }

    public function getDesc2Es(): ?string
    {
        return $this->desc2Es;
    }

    public function setDesc2En(?string $desc2En): self
    {
        $this->desc2En = $desc2En;

        return $this;
    }

    public function setDesc2Es(?string $desc2Es): self
    {
        $this->desc2Es = $desc2Es;

        return $this;
    }

    public function getDesc3En(): ?string
    {
        return $this->desc3En;
    }

    public function getDesc3Es(): ?string
    {
        return $this->desc3Es;
    }

    public function setDesc3En(?string $desc3En): self
    {
        $this->desc3En = $desc3En;

        return $this;
    }

    public function setDesc3Es(?string $desc3Es): self
    {
        $this->desc3Es = $desc3Es;

        return $this;
    }

    public function getTabTitleEn(): ?string
    {
        return $this->tabTitleEn;
    }

    public function getTabTitleEs(): ?string
    {
        return $this->tabTitleEs;
    }

    public function setTabTitleEn(?string $tabTitleEn): self
    {
        $this->tabTitleEn = $tabTitleEn;

        return $this;
    }

    public function setTabTitleEs(?string $tabTitleEs): self
    {
        $this->tabTitleEs = $tabTitleEs;

        return $this;
    }

    public function getLeadEn(): ?string
    {
        return $this->leadEn;
    }

    public function getLeadEs(): ?string
    {
        return $this->leadEs;
    }

    public function setLeadEn(?string $leadEn): self
    {
        $this->leadEn = $leadEn;

        return $this;
    }

    public function setLeadEs(?string $leadEs): self
    {
        $this->leadEs = $leadEs;

        return $this;
    }

    public function getDescEn(): ?string
    {
        return $this->descEn;
    }

    public function getDescEs(): ?string
    {
        return $this->descEs;
    }

    public function setDescEn(?string $descEn): self
    {
        $this->descEn = $descEn;

        return $this;
    }

    public function setDescEs(?string $descEs): self
    {
        $this->descEs = $descEs;

        return $this;
    }

    /** @return list<array{q: string, a: string}>|null */
    public function getFaqEn(): ?array
    {
        return $this->faqEn;
    }

    /** @return list<array{q: string, a: string}>|null */
    public function getFaqEs(): ?array
    {
        return $this->faqEs;
    }

    public function setFaqEn(?array $faqEn): self
    {
        $this->faqEn = $faqEn;

        return $this;
    }

    public function setFaqEs(?array $faqEs): self
    {
        $this->faqEs = $faqEs;

        return $this;
    }
}

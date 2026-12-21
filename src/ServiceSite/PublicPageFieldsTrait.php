<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Публічна сторінка запису (app.entity_pages): slug по мовах, SEO-поля, noindex. Спільне для ServiceWork (кейси) і
 * ServiceTeamMember (команда). Усе необов'язкове: запис без slug_uk сторінки не має (лишається галереєю чи блоком).
 * Мовні геттери потрібні LocalizedFieldsTrait::loc() (get<Поле><Uk|Ru|En|Es>).
 * Клас має знати власний заголовок мовою: pageTitle($locale).
 */
trait PublicPageFieldsTrait
{
    #[ORM\Column(length: 160, nullable: true)]
    #[Assert\Regex(pattern: '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', message: 'Слаг — лише латиниця в нижньому регістрі, цифри й дефіс.')]
    private ?string $slugUk = null;

    #[ORM\Column(length: 160, nullable: true)]
    #[Assert\Regex(pattern: '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', message: 'Слаг — лише латиниця в нижньому регістрі, цифри й дефіс.')]
    private ?string $slugRu = null;

    #[ORM\Column(length: 160, nullable: true)]
    #[Assert\Regex(pattern: '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', message: 'Слаг — лише латиниця в нижньому регістрі, цифри й дефіс.')]
    private ?string $slugEn = null;

    #[ORM\Column(length: 160, nullable: true)]
    #[Assert\Regex(pattern: '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', message: 'Слаг — лише латиниця в нижньому регістрі, цифри й дефіс.')]
    private ?string $slugEs = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $metaTitleUk = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $metaTitleRu = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $metaTitleEn = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $metaTitleEs = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $metaDescUk = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $metaDescRu = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $metaDescEn = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $metaDescEs = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $h1Uk = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $h1Ru = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $h1En = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $h1Es = null;

    /** Поза індексом: meta robots noindex, follow + X-Robots-Tag, без sitemap.xml */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $noindex = false;

    /** Заголовок запису мовою (назва кейса, ім'я майстра): фолбек H1 і крихт */
    abstract public function pageTitle(string $locale): string;

    /** Чи має запис публічну сторінку: є слаг uk (адреса без нього не будується) */
    public function hasPublicPage(): bool
    {
        return $this->slugUk !== null && $this->slugUk !== '';
    }

    /** Слаг адреси мовою: порожній ru/en/es → uk (як у ServicePage) */
    public function slug(string $locale): string
    {
        return (string) $this->loc('slug', $locale);
    }

    /** H1 мовою: свій H1 > заголовок */
    public function h1(string $locale): string
    {
        return (string) ($this->locRaw('h1', $locale) ?: $this->pageTitle($locale));
    }

    public function getSlugUk(): ?string
    {
        return $this->slugUk;
    }

    public function setSlugUk(?string $v): self
    {
        $this->slugUk = self::blankToNull($v);

        return $this;
    }

    public function getSlugRu(): ?string
    {
        return $this->slugRu;
    }

    public function setSlugRu(?string $v): self
    {
        $this->slugRu = self::blankToNull($v);

        return $this;
    }

    public function getSlugEn(): ?string
    {
        return $this->slugEn;
    }

    public function setSlugEn(?string $v): self
    {
        $this->slugEn = self::blankToNull($v);

        return $this;
    }

    public function getSlugEs(): ?string
    {
        return $this->slugEs;
    }

    public function setSlugEs(?string $v): self
    {
        $this->slugEs = self::blankToNull($v);

        return $this;
    }

    public function getMetaTitleUk(): ?string
    {
        return $this->metaTitleUk;
    }

    public function setMetaTitleUk(?string $v): self
    {
        $this->metaTitleUk = $v;

        return $this;
    }

    public function getMetaTitleRu(): ?string
    {
        return $this->metaTitleRu;
    }

    public function setMetaTitleRu(?string $v): self
    {
        $this->metaTitleRu = $v;

        return $this;
    }

    public function getMetaTitleEn(): ?string
    {
        return $this->metaTitleEn;
    }

    public function setMetaTitleEn(?string $v): self
    {
        $this->metaTitleEn = $v;

        return $this;
    }

    public function getMetaTitleEs(): ?string
    {
        return $this->metaTitleEs;
    }

    public function setMetaTitleEs(?string $v): self
    {
        $this->metaTitleEs = $v;

        return $this;
    }

    public function getMetaDescUk(): ?string
    {
        return $this->metaDescUk;
    }

    public function setMetaDescUk(?string $v): self
    {
        $this->metaDescUk = $v;

        return $this;
    }

    public function getMetaDescRu(): ?string
    {
        return $this->metaDescRu;
    }

    public function setMetaDescRu(?string $v): self
    {
        $this->metaDescRu = $v;

        return $this;
    }

    public function getMetaDescEn(): ?string
    {
        return $this->metaDescEn;
    }

    public function setMetaDescEn(?string $v): self
    {
        $this->metaDescEn = $v;

        return $this;
    }

    public function getMetaDescEs(): ?string
    {
        return $this->metaDescEs;
    }

    public function setMetaDescEs(?string $v): self
    {
        $this->metaDescEs = $v;

        return $this;
    }

    public function getH1Uk(): ?string
    {
        return $this->h1Uk;
    }

    public function setH1Uk(?string $v): self
    {
        $this->h1Uk = self::blankToNull($v);

        return $this;
    }

    public function getH1Ru(): ?string
    {
        return $this->h1Ru;
    }

    public function setH1Ru(?string $v): self
    {
        $this->h1Ru = self::blankToNull($v);

        return $this;
    }

    public function getH1En(): ?string
    {
        return $this->h1En;
    }

    public function setH1En(?string $v): self
    {
        $this->h1En = self::blankToNull($v);

        return $this;
    }

    public function getH1Es(): ?string
    {
        return $this->h1Es;
    }

    public function setH1Es(?string $v): self
    {
        $this->h1Es = self::blankToNull($v);

        return $this;
    }

    public function isNoindex(): bool
    {
        return $this->noindex;
    }

    public function setNoindex(bool $noindex): self
    {
        $this->noindex = $noindex;

        return $this;
    }

    private static function blankToNull(?string $v): ?string
    {
        $v = $v !== null ? trim($v) : null;

        return $v === '' ? null : $v;
    }
}

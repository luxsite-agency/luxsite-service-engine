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
    use H1FieldsTrait;
    use NoindexTrait;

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
}

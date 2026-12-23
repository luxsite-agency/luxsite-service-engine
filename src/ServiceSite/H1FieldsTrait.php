<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

use Doctrine\ORM\Mapping as ORM;

/**
 * Свій H1 сторінки запису по мовах; порожній = заголовок запису мовою (pageTitle). Мовні геттери потрібні
 * LocalizedFieldsTrait::locRaw().
 */
trait H1FieldsTrait
{
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $h1Uk = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $h1Ru = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $h1En = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $h1Es = null;

    /** Заголовок запису мовою (назва кейса, ім'я майстра, назва послуги): фолбек H1 і крихт */
    abstract public function pageTitle(string $locale): string;

    /** H1 мовою: свій H1 > заголовок */
    public function h1(string $locale): string
    {
        return (string) ($this->locRaw('h1', $locale) ?: $this->pageTitle($locale));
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

    private static function blankToNull(?string $v): ?string
    {
        $v = $v !== null ? trim($v) : null;

        return $v === '' ? null : $v;
    }
}

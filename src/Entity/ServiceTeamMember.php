<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Entity;

use App\Doctrine\TimestampableInterface;
use App\Doctrine\TimestampsTrait;
use App\Repository\ServiceTeamMemberRepository;
use App\ServiceSite\ExtraFieldsTrait;
use App\ServiceSite\LocalizedFieldsTrait;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Validator\Constraints as Assert;
use Vich\UploaderBundle\Mapping\Attribute as Vich;

/**
 * Майстер команди (блок «Наша команда»). Скоупиться по місту.
 * Окрема сутність (не JSON у ServiceCity), бо фото — через Vich.
 */
#[UniqueEntity(fields: ['city', 'slugUk'], errorPath: 'slugUk', message: 'Слаг uk уже використовується в цьому місті.')]
#[UniqueEntity(fields: ['city', 'slugRu'], errorPath: 'slugRu', message: 'Слаг ru уже використовується в цьому місті.')]
#[UniqueEntity(fields: ['city', 'slugEn'], errorPath: 'slugEn', message: 'Слаг en уже використовується в цьому місті.')]
#[UniqueEntity(fields: ['city', 'slugEs'], errorPath: 'slugEs', message: 'Слаг es уже використовується в цьому місті.')]
#[ORM\Entity(repositoryClass: ServiceTeamMemberRepository::class)]
#[ORM\Table(name: 'service_team_member')]
#[ORM\Index(columns: ['city_id', 'active', 'position'], name: 'idx_svc_team_city_active')]
#[Vich\Uploadable]
class ServiceTeamMember implements TimestampableInterface
{
    use ExtraFieldsTrait;
    use LocalizedFieldsTrait;
    use \App\ServiceSite\PublicPageFieldsTrait;
    use TimestampsTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ServiceCity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?ServiceCity $city = null;

    #[ORM\Column(length: 128)]
    private string $nameUk = '';

    #[ORM\Column(length: 128, nullable: true)]
    private ?string $nameEn = null;

    #[ORM\Column(length: 128, nullable: true)]
    private ?string $nameEs = null;

    #[ORM\Column(length: 128, nullable: true)]
    private ?string $nameRu = null;

    /** Роль/спеціалізація («Електромонтажник, стаж 12 років») */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $roleUk = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $roleEn = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $roleEs = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $roleRu = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $descUk = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $descEn = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $descEs = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $descRu = null;

    #[Assert\Image(maxSize: '10M', mimeTypes: ['image/jpeg', 'image/png', 'image/webp'], maxWidth: 8000, maxHeight: 8000, mimeTypesMessage: 'Дозволено лише JPG/PNG/WebP.')]
    #[Vich\UploadableField(mapping: 'service_team_media', fileNameProperty: 'imageName')]
    private ?File $imageFile = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $imageName = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $imageAlt = null;

    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    private int $position = 0;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
    private bool $active = true;

    public function getId(): ?int
    {
        return $this->id;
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

    public function getNameUk(): string
    {
        return $this->nameUk;
    }

    public function setNameUk(string $nameUk): self
    {
        $this->nameUk = $nameUk;

        return $this;
    }

    public function getNameRu(): ?string
    {
        return $this->nameRu;
    }

    public function setNameRu(?string $nameRu): self
    {
        $this->nameRu = $nameRu;

        return $this;
    }

    public function getRoleUk(): ?string
    {
        return $this->roleUk;
    }

    public function setRoleUk(?string $roleUk): self
    {
        $this->roleUk = $roleUk;

        return $this;
    }

    public function getRoleRu(): ?string
    {
        return $this->roleRu;
    }

    public function setRoleRu(?string $roleRu): self
    {
        $this->roleRu = $roleRu;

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

    public function getImageFile(): ?File
    {
        return $this->imageFile;
    }

    public function setImageFile(?File $imageFile): self
    {
        $this->imageFile = $imageFile;
        if ($imageFile !== null) {
            // інакше Doctrine не бачить змін і Vich не збереже файл
            $this->setUpdatedAt(new \DateTime());
        }

        return $this;
    }

    public function getImageName(): ?string
    {
        return $this->imageName;
    }

    public function setImageName(?string $imageName): self
    {
        $this->imageName = $imageName;

        return $this;
    }

    public function getImageAlt(): ?string
    {
        return $this->imageAlt;
    }

    public function setImageAlt(?string $imageAlt): self
    {
        $this->imageAlt = $imageAlt;

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): self
    {
        $this->position = $position;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): self
    {
        $this->active = $active;

        return $this;
    }

    public function pageTitle(string $locale): string
    {
        return (string) ($this->loc('name', $locale) ?: $this->nameUk);
    }

    public function __toString(): string
    {
        return $this->nameUk;
    }

    public function getNameEn(): ?string
    {
        return $this->nameEn;
    }

    public function getNameEs(): ?string
    {
        return $this->nameEs;
    }

    public function setNameEn(?string $nameEn): self
    {
        $this->nameEn = $nameEn;

        return $this;
    }

    public function setNameEs(?string $nameEs): self
    {
        $this->nameEs = $nameEs;

        return $this;
    }

    public function getRoleEn(): ?string
    {
        return $this->roleEn;
    }

    public function getRoleEs(): ?string
    {
        return $this->roleEs;
    }

    public function setRoleEn(?string $roleEn): self
    {
        $this->roleEn = $roleEn;

        return $this;
    }

    public function setRoleEs(?string $roleEs): self
    {
        $this->roleEs = $roleEs;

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
}

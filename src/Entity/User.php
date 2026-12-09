<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Entity;

use App\Doctrine\TimestampableInterface;
use App\Doctrine\TimestampsTrait;
use App\Repository\UserRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: '`user`')]
class User implements UserInterface, PasswordAuthenticatedUserInterface, \Stringable, TimestampableInterface
{
    use TimestampsTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 190, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Email]
    private string $email = '';

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $roles = [];

    #[ORM\Column]
    private string $password = '';

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
    private bool $active = true;

    /** Тимчасове поле форми адмінки (НЕ зберігається): хешується в password при create/update */
    private ?string $plainPassword = null;

    /** Google sub (ID) для входу через Google; null = локальний акаунт. OIDC-спека: sub до 255 символів */
    #[ORM\Column(length: 255, unique: true, nullable: true)]
    private ?string $googleId = null;

    /** Публічне ім'я (з Google-профілю) — показується біля відгуків */
    #[ORM\Column(length: 128, nullable: true)]
    private ?string $displayName = null;

    #[ORM\Column(length: 512, nullable: true)]
    private ?string $avatarUrl = null;

    /**
     * Бренди, з якими користувач працює через API, MCP і студію (slug-и ServiceSite; 22.10.2026). null — усі (так
     * працювали користувачі до цього поля). Межа для токенів: токен не може дати більше брендів, ніж має власник.
     * З 07.12.2026 — і межа розділів адмінки для не адміна (App\Security\AdminSiteScope, фільтр site_scope).
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $sites = null;

    /** @return list<string>|null */
    public function getSites(): ?array
    {
        return $this->sites;
    }

    /** @param list<string>|null $sites порожній список = null (усі бренди) */
    public function setSites(?array $sites): self
    {
        $sites = $sites === null ? [] : array_values(array_unique(array_filter($sites, 'is_string')));
        $this->sites = $sites === [] ? null : $sites;

        return $this;
    }

    public function canAccessSite(ServiceSite $site): bool
    {
        return $this->sites === null || \in_array($site->getSlug(), $this->sites, true);
    }

    public function getGoogleId(): ?string
    {
        return $this->googleId;
    }

    public function setGoogleId(?string $googleId): self
    {
        $this->googleId = $googleId;

        return $this;
    }

    public function getDisplayName(): ?string
    {
        return $this->displayName;
    }

    public function setDisplayName(?string $displayName): self
    {
        $this->displayName = $displayName;

        return $this;
    }

    public function getAvatarUrl(): ?string
    {
        return $this->avatarUrl;
    }

    public function setAvatarUrl(?string $avatarUrl): self
    {
        $this->avatarUrl = $avatarUrl;

        return $this;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = $email;

        return $this;
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        $roles = $this->roles;
        $roles[] = 'ROLE_USER';

        return array_unique($roles);
    }

    /** @param list<string> $roles */
    public function setRoles(array $roles): static
    {
        $this->roles = $roles;

        return $this;
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function setPassword(string $password): static
    {
        $this->password = $password;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): static
    {
        $this->active = $active;

        return $this;
    }

    public function getPlainPassword(): ?string
    {
        return $this->plainPassword;
    }

    public function setPlainPassword(?string $plainPassword): static
    {
        $this->plainPassword = $plainPassword;

        return $this;
    }

    public function eraseCredentials(): void
    {
        $this->plainPassword = null;
    }

    public function __toString(): string
    {
        return $this->email;
    }
}

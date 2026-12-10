<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Entity;

use App\Doctrine\TimestampableInterface;
use App\Doctrine\TimestampsTrait;
use App\Repository\ServiceLeadRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Заявка з форми (модалка/інлайн). На відміну від Joomla-версії — персиститься
 * в БД і маршрутизується по місту (email міста), а не на хардкод-адреси.
 */
#[ORM\Entity(repositoryClass: ServiceLeadRepository::class)]
#[ORM\Table(name: 'service_lead')]
#[ORM\Index(columns: ['city_id', 'processed', 'created_at'], name: 'idx_svc_lead_city_processed')]
#[ORM\Index(columns: ['crm_external_id', 'created_at'], name: 'idx_svc_lead_crm')]
class ServiceLead implements TimestampableInterface
{
    use TimestampsTrait;

    /** crm_system заявки приймача сайту (app.site_receiver): він сам повідомив власника, app:crm:sync її не бере */
    public const string CRM_SITE_RECEIVER = 'site_receiver';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ServiceCity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?ServiceCity $city = null;

    /** id запису в старій CMS (ідемпотентний імпорт app:joomla:import); null = створено в рушії */
    #[ORM\Column(nullable: true)]
    private ?int $legacyId = null;

    #[ORM\Column(length: 32)]
    private string $phone = '';

    #[ORM\Column(length: 128, nullable: true)]
    private ?string $name = null;

    /** Email з форми (поле email, необов'язкове): лист-сповіщення, адмінка, контакт у CRM */
    #[ORM\Column(length: 180, nullable: true)]
    private ?string $email = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $message = null;

    /**
     * Довільні поля форми, дозволені паком (app.lead.extra_fields, LeadExtraFields): {ключ: значення}.
     *
     * @var array<string, string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $extra = null;

    /** Послуга з кнопки «Замовити» (поле service форми) — окремо від повідомлення, у листі, адмінці, CRM і dataLayer */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $service = null;

    /** Звідки заявка (поле context форми: «шапка», «картка ціни», «доставка»…) */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $context = null;

    /**
     * Файли заявки (app.lead_files): видаляються разом із нею.
     *
     * @var Collection<int, ServiceLeadFile>
     */
    #[ORM\OneToMany(targetEntity: ServiceLeadFile::class, mappedBy: 'lead', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $files;

    /** Сторінка, з якої відправлено форму */
    #[ORM\Column(length: 512, nullable: true)]
    private ?string $pageUrl = null;

    #[ORM\Column(length: 2, options: ['default' => 'uk'])]
    private string $locale = 'uk';

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $processed = false;

    /**
     * Причина, з якої LeadSpamGuard визнав заявку спамом (honeypot, too-fast, url:message…); null — звичайна заявка.
     * Спам не йде в пошту й CRM, не рахується конверсією; в адмінці — бейдж, фільтр «Спам» і дія «Не спам».
     */
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $spamReason = null;

    // - Джерело переходу: заповнюється прихованими полями форми -

    #[ORM\Column(length: 128, nullable: true)]
    private ?string $utmSource = null;

    #[ORM\Column(length: 128, nullable: true)]
    private ?string $utmMedium = null;

    #[ORM\Column(length: 191, nullable: true)]
    private ?string $utmCampaign = null;

    #[ORM\Column(length: 191, nullable: true)]
    private ?string $utmContent = null;

    #[ORM\Column(length: 191, nullable: true)]
    private ?string $utmTerm = null;

    /** gclid, fbclid тощо - ідентифікатор кліку рекламної системи. */
    #[ORM\Column(length: 191, nullable: true)]
    private ?string $clickId = null;

    #[ORM\Column(length: 512, nullable: true)]
    private ?string $referrer = null;

    /** Перша сторінка візиту - показує, який матеріал привів людину. */
    #[ORM\Column(length: 512, nullable: true)]
    private ?string $landingUrl = null;

    /**
     * Додаткові поля форми (app.lead_fields паку — запис на прийом, запит на розрахунок): {ключ: значення}; select —
     * підпис обраного варіанта українською, date — Y-m-d. Читабельна копія — у message. null = форма без додаткових полів.
     *
     * @var array<string, string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $details = null;

    /** Коли людина поставила галочку згоди на обробку персональних даних (app.lead_consent); null — згоду не питали. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $consentAt = null;

    // - CRM сайту (app.crm, конектор App\ServiceSite\Crm\LeadCrmConnector) -

    /** Ід запису в CRM (лід Pipedrive - uuid, угода Bitrix24 - число); null - ще не відправлено, черга app:crm:sync. */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $crmExternalId = null;

    /** Код CRM, у яку пішла заявка (pipedrive, bitrix24): після зміни CRM сайту видно, де шукати старі записи. */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $crmSystem = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $crmSyncedAt = null;

    /** Остання помилка відправки - видно в адмінці, чекає на app:crm:sync. */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $crmError = null;

    public function __construct()
    {
        $this->files = new ArrayCollection();
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): self
    {
        $email = $email !== null ? trim($email) : '';
        $this->email = $email !== '' ? $email : null;

        return $this;
    }

    /** @return array<string, string>|null */
    public function getExtra(): ?array
    {
        return $this->extra;
    }

    /** @param array<string, string>|null $extra */
    public function setExtra(?array $extra): self
    {
        $this->extra = $extra === null || $extra === [] ? null : $extra;

        return $this;
    }

    /** Довільні поля рядками «ключ: значення» — віртуальне поле перегляду заявки (підписи паку підставляє адмінка) */
    public function getExtraText(): string
    {
        $rows = [];
        foreach ((array) $this->extra as $key => $value) {
            $rows[] = $key . ': ' . $value;
        }

        return implode("\n", $rows);
    }

    public function getService(): ?string
    {
        return $this->service;
    }

    public function setService(?string $service): self
    {
        $this->service = $service;

        return $this;
    }

    public function getContext(): ?string
    {
        return $this->context;
    }

    public function setContext(?string $context): self
    {
        $this->context = $context;

        return $this;
    }

    /** @return Collection<int, ServiceLeadFile> */
    public function getFiles(): Collection
    {
        return $this->files;
    }

    /** Кількість файлів — для колонки списку заявок в адмінці */
    public function getFilesCount(): int
    {
        return $this->files->count();
    }

    public function addFile(ServiceLeadFile $file): self
    {
        if (!$this->files->contains($file)) {
            $this->files->add($file);
            $file->setLead($this);
        }

        return $this;
    }

    public function removeFile(ServiceLeadFile $file): self
    {
        $this->files->removeElement($file);

        return $this;
    }

    public function getLegacyId(): ?int
    {
        return $this->legacyId;
    }

    public function setLegacyId(?int $legacyId): self
    {
        $this->legacyId = $legacyId;

        return $this;
    }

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

    public function getPhone(): string
    {
        return $this->phone;
    }

    public function setPhone(string $phone): self
    {
        $this->phone = $phone;

        return $this;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getMessage(): ?string
    {
        return $this->message;
    }

    public function setMessage(?string $message): self
    {
        $this->message = $message;

        return $this;
    }

    public function getPageUrl(): ?string
    {
        return $this->pageUrl;
    }

    public function setPageUrl(?string $pageUrl): self
    {
        $this->pageUrl = $pageUrl;

        return $this;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function setLocale(string $locale): self
    {
        $this->locale = $locale;

        return $this;
    }

    public function isProcessed(): bool
    {
        return $this->processed;
    }

    public function setProcessed(bool $processed): self
    {
        $this->processed = $processed;

        return $this;
    }

    public function getSpamReason(): ?string
    {
        return $this->spamReason;
    }

    public function setSpamReason(?string $spamReason): self
    {
        $this->spamReason = $spamReason;

        return $this;
    }

    public function isSpam(): bool
    {
        return $this->spamReason !== null;
    }

    public function getUtmSource(): ?string
    {
        return $this->utmSource;
    }

    public function setUtmSource(?string $utmSource): self
    {
        $this->utmSource = $utmSource;

        return $this;
    }

    public function getUtmMedium(): ?string
    {
        return $this->utmMedium;
    }

    public function setUtmMedium(?string $utmMedium): self
    {
        $this->utmMedium = $utmMedium;

        return $this;
    }

    public function getUtmCampaign(): ?string
    {
        return $this->utmCampaign;
    }

    public function setUtmCampaign(?string $utmCampaign): self
    {
        $this->utmCampaign = $utmCampaign;

        return $this;
    }

    public function getUtmContent(): ?string
    {
        return $this->utmContent;
    }

    public function setUtmContent(?string $utmContent): self
    {
        $this->utmContent = $utmContent;

        return $this;
    }

    public function getUtmTerm(): ?string
    {
        return $this->utmTerm;
    }

    public function setUtmTerm(?string $utmTerm): self
    {
        $this->utmTerm = $utmTerm;

        return $this;
    }

    public function getClickId(): ?string
    {
        return $this->clickId;
    }

    public function setClickId(?string $clickId): self
    {
        $this->clickId = $clickId;

        return $this;
    }

    public function getReferrer(): ?string
    {
        return $this->referrer;
    }

    public function setReferrer(?string $referrer): self
    {
        $this->referrer = $referrer;

        return $this;
    }

    public function getLandingUrl(): ?string
    {
        return $this->landingUrl;
    }

    public function setLandingUrl(?string $landingUrl): self
    {
        $this->landingUrl = $landingUrl;

        return $this;
    }

    public function getCrmExternalId(): ?string
    {
        return $this->crmExternalId;
    }

    public function setCrmExternalId(?string $crmExternalId): self
    {
        $this->crmExternalId = $crmExternalId;

        return $this;
    }

    public function getCrmSystem(): ?string
    {
        return $this->crmSystem;
    }

    public function setCrmSystem(?string $crmSystem): self
    {
        $this->crmSystem = $crmSystem;

        return $this;
    }

    public function getCrmSyncedAt(): ?\DateTimeImmutable
    {
        return $this->crmSyncedAt;
    }

    public function setCrmSyncedAt(?\DateTimeImmutable $crmSyncedAt): self
    {
        $this->crmSyncedAt = $crmSyncedAt;

        return $this;
    }

    public function getCrmError(): ?string
    {
        return $this->crmError;
    }

    public function setCrmError(?string $crmError): self
    {
        $this->crmError = $crmError;

        return $this;
    }

    /** @return array<string, string>|null */
    public function getDetails(): ?array
    {
        return $this->details;
    }

    /** @param array<string, string>|null $details */
    public function setDetails(?array $details): self
    {
        $this->details = $details === [] ? null : $details;

        return $this;
    }

    /** Значення додаткових полів одним рядком для списку заявок в адмінці («Консультація · 25.10.2026»). */
    public function getDetailsShort(): ?string
    {
        $values = array_filter(array_map('strval', $this->details ?? []), static fn (string $v): bool => $v !== '');

        return $values !== [] ? implode(' · ', $values) : null;
    }

    public function getConsentAt(): ?\DateTimeImmutable
    {
        return $this->consentAt;
    }

    public function setConsentAt(?\DateTimeImmutable $consentAt): self
    {
        $this->consentAt = $consentAt;

        return $this;
    }

    public function __toString(): string
    {
        return $this->phone . ($this->name ? ' - ' . $this->name : '');
    }
}

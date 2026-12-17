<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

use App\Entity\ServiceLead;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Email-сповіщення про нову заявку на адреси міста. Best effort: заявка
 * вже в БД (черга в адмінці), падіння SMTP її не втрачає. Спільний для
 * LeadController (проста форма) і CalculatorController (заявка з розрахунком).
 */
final class LeadNotifier
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
        private readonly TranslatorInterface $translator,
        #[Autowire('%app.lead_mail_locale%')]
        private readonly string $locale,
        // Gmail SMTP вимагає from = автентифікований акаунт; порожньо = noreply@апекс бренду
        #[Autowire(env: 'MAIL_FROM')]
        private readonly string $mailFrom = '',
        private readonly ?LeadFiles $files = null,
        private readonly ?LeadExtraFields $extraFields = null,
    ) {
    }

    /**
     * @param string $subjectPrefix ключ теми: lead або calculator
     * @param string $fallbackHost хост запиту, коли в бренду нема апекс-домену
     *
     * @return bool лист прийняв поштовий сервер (false — нема адресата або збій, причина в лозі)
     */
    public function notify(ServiceLead $lead, string $subjectPrefix, string $fallbackHost): bool
    {
        $city = $lead->getCity();
        $leadTo = $city?->getLeadEmails() ?? $city?->getEmail();
        if ($city === null || $leadTo === null) {
            return false;
        }

        // у subject не пускаємо CR/LF і хвости (Mime кодує, але вхід чистимо самі)
        $subjectPhone = mb_substr((string) preg_replace('/\s+/', ' ', $lead->getPhone()), 0, 32);
        // кілька адресатів через кому (пересилка в кілька скриньок)
        $recipients = array_filter(array_map('trim', explode(',', $leadTo)));
        if ($recipients === []) {
            $this->logger->warning('Заявка без адресатів: у міста порожні lead_emails і email.');

            return false;
        }

        try {
            $fromDomain = $city->getSite()?->getApexDomain() ?? $fallbackHost;
            $from = $this->mailFrom !== '' ? $this->mailFrom : 'noreply@' . $fromDomain;
            $mailLocale = $this->locale === 'uk' ? 'uk' : 'en';
            $host = $city->publicHost();
            $cityName = $this->locale === 'uk' ? $city->getNameNomUk() : $city->getName($this->locale);
            $cityName = $cityName === '' ? $city->getNameNomUk() : $cityName;
            $subjectKey = match ($subjectPrefix) {
                'lead', 'Заявка' => 'subject.lead',
                'calculator', 'Заявка з калькулятора' => 'subject.calculator',
                default => 'subject.custom',
            };
            $subject = $this->translate($subjectKey, $mailLocale, [
                '%prefix%' => $subjectPrefix,
                '%host%' => $host,
                '%phone%' => $subjectPhone,
                '%city%' => $cityName,
            ]);
            $body = $this->translate('body', $mailLocale, [
                '%phone%' => $lead->getPhone(),
                '%name%' => $lead->getName() ?? '-',
                '%extra%' => $this->extraLines($lead, $mailLocale),
                '%message%' => $lead->getMessage() ?? '-',
                '%files%' => $this->fileLines($lead, $mailLocale),
                '%source%' => LeadAttribution::summary($lead, $this->translator, $mailLocale),
                '%page%' => self::pageLink($lead, $city),
                // Український лист історично показує тут адресу міста.
                '%city%' => $mailLocale === 'uk' ? $host . $city->apexFolder() : $cityName,
            ]);
            if ($lead->getConsentAt() !== null) {
                $body .= "\n" . $this->translate('consent', $mailLocale, [
                    '%date%' => $lead->getConsentAt()->format('d.m.Y H:i'),
                ]);
            }

            $mail = (new Email())
                ->from(new Address($from, $city->getSite()?->getName() ?? $this->translate('sender', $mailLocale)))
                ->to(...$recipients)
                ->subject($subject)
                ->text($body);
            // відповідь на лист іде людині, що лишила заявку (адресу вже перевірено у формі)
            if ($lead->getEmail() !== null) {
                $mail->replyTo($lead->getEmail());
            }
            $this->mailer->send($mail);

            return true;
        } catch (\Throwable $e) {
            // заявка вже в БД (черга в адмінці) - мейл лише дублює
            $this->logger->error('Не вдалося надіслати мейл заявки: ' . $e->getMessage(), ['lead_id' => $lead->getId()]);

            return false;
        }
    }

    /** Email, послуга, контекст і довільні поля форми (рядки є, лише коли поля заповнені — листи без них не змінюються) */
    private function extraLines(ServiceLead $lead, string $locale): string
    {
        $rows = '';
        if ($lead->getEmail() !== null) {
            $rows .= $this->translate('email', $locale, ['%value%' => $lead->getEmail()]) . "\n";
        }
        if ($lead->getService() !== null) {
            $rows .= $this->translate('service', $locale, ['%value%' => $lead->getService()]) . "\n";
        }
        if ($lead->getContext() !== null) {
            $rows .= $this->translate('context', $locale, ['%value%' => $lead->getContext()]) . "\n";
        }
        foreach ($this->extraFields?->lines($lead->getExtra()) ?? [] as $line) {
            $rows .= $line . "\n";
        }

        return $rows;
    }

    /** Файли заявки — посиланнями на адмінку (самі файли листом не шлемо: персональні дані в пошті) */
    private function fileLines(ServiceLead $lead, string $locale): string
    {
        $rows = $this->files?->lines($lead->getFiles()) ?? [];

        return $rows === [] ? '' : "\n" . $this->translate('files', $locale) . "\n" . implode("\n", $rows) . "\n";
    }

    /** @param array<string, string> $parameters */
    private function translate(string $key, string $locale, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, 'lead_mail', $locale);
    }

    /** Повне посилання на сторінку заявки: у пошті відносний шлях некликабельний. */
    private static function pageLink(ServiceLead $lead, \App\Entity\ServiceCity $city): string
    {
        $path = $lead->getPageUrl();
        if ($path === null || $path === '') {
            return '-';
        }
        return $city->publicPageUrl($path);
    }
}

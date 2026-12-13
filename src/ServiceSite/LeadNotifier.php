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
        // Gmail SMTP вимагає from = автентифікований акаунт; порожньо = noreply@апекс бренду
        #[Autowire(env: 'MAIL_FROM')]
        private readonly string $mailFrom = '',
        private readonly ?LeadFiles $files = null,
        private readonly ?LeadExtraFields $extraFields = null,
    ) {
    }

    /**
     * @param string $subjectPrefix «Заявка» або «Заявка з калькулятора»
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
            $mail = (new Email())
                ->from(new Address($from, $city->getSite()?->getName() ?? 'Заявки'))
                ->to(...$recipients)
                ->subject(sprintf('%s з %s: %s (%s)', $subjectPrefix, $city->publicHost(), $subjectPhone, $city->getNameNomUk()))
                ->text(sprintf(
                    "Телефон: %s\nІм'я: %s\n%sПовідомлення:\n%s\n%s\nДжерело: %s\nСторінка: %s\nМісто: %s",
                    $lead->getPhone(),
                    $lead->getName() ?? '-',
                    $this->extraLines($lead),
                    // додаткові поля форми (app.lead_fields) уже в кінці message рядками «Поле: значення»
                    $lead->getMessage() ?? '-',
                    $this->fileLines($lead),
                    LeadAttribution::summary($lead),
                    self::pageLink($lead, $city->publicHost()),
                    $city->publicHost(),
                ) . ($lead->getConsentAt() !== null
                    ? "\nЗгода на обробку персональних даних: так (" . $lead->getConsentAt()->format('d.m.Y H:i') . ')'
                    : ''));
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
    private function extraLines(ServiceLead $lead): string
    {
        $rows = '';
        if ($lead->getEmail() !== null) {
            $rows .= 'Email: ' . $lead->getEmail() . "\n";
        }
        if ($lead->getService() !== null) {
            $rows .= 'Послуга: ' . $lead->getService() . "\n";
        }
        if ($lead->getContext() !== null) {
            $rows .= 'Звідки: ' . $lead->getContext() . "\n";
        }
        foreach ($this->extraFields?->lines($lead->getExtra()) ?? [] as $line) {
            $rows .= $line . "\n";
        }

        return $rows;
    }

    /** Файли заявки — посиланнями на адмінку (самі файли листом не шлемо: персональні дані в пошті) */
    private function fileLines(ServiceLead $lead): string
    {
        $rows = $this->files?->lines($lead->getFiles()) ?? [];

        return $rows === [] ? '' : "\nФайли (відкриваються після входу в адмінку):\n" . implode("\n", $rows) . "\n";
    }

    /** Повне посилання на сторінку заявки: у пошті відносний шлях некликабельний. */
    private static function pageLink(ServiceLead $lead, string $host): string
    {
        $path = $lead->getPageUrl();
        if ($path === null || $path === '') {
            return '-';
        }
        if (str_starts_with($path, 'http')) {
            return $path;
        }

        return 'https://' . $host . $path;
    }
}

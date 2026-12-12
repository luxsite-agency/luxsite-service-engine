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
 * Заявка з англійської сторінки (locale en, 12.12.2026) — увесь лист англійською: адресати — американські компанії,
 * українські тема й мітки потрапляли в спам. uk/ru — без змін.
 */
final class LeadNotifier
{
    /** Префікси теми з контролерів → англійські (контролери шлють українські, мапимо тут) */
    private const EN_PREFIX = [
        'Заявка' => 'New request',
        'Заявка з калькулятора' => 'Calculator request',
        'Повідомлення' => 'New message',
    ];

    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
        // Gmail SMTP вимагає from = автентифікований акаунт; порожньо = noreply@апекс бренду
        #[Autowire(env: 'MAIL_FROM')]
        private readonly string $mailFrom = '',
    ) {
    }

    /**
     * @param string $subjectPrefix «Заявка», «Заявка з калькулятора» або «Повідомлення» (для en — EN_PREFIX)
     * @param string $fallbackHost хост запиту, коли в бренду нема апекс-домену
     */
    public function notify(ServiceLead $lead, string $subjectPrefix, string $fallbackHost): void
    {
        $city = $lead->getCity();
        $leadTo = $city?->getLeadEmails() ?? $city?->getEmail();
        if ($city === null || $leadTo === null) {
            return;
        }

        // у subject не пускаємо CR/LF і хвости (Mime кодує, але вхід чистимо самі)
        // форма зв'язку контентного сайту (22.10.2026): замість телефону — email; заявки сервісних сайтів — як були
        $email = $lead->getEmail();
        $subjectPhone = mb_substr((string) preg_replace('/\s+/', ' ', $email ?? $lead->getPhone()), 0, $email !== null ? 190 : 32);
        // кілька адресатів через кому (пересилка в кілька скриньок)
        $recipients = array_filter(array_map('trim', explode(',', $leadTo)));
        if ($recipients === []) {
            $this->logger->warning('Заявка без адресатів: у міста порожні lead_emails і email.');

            return;
        }

        try {
            $site = $city->getSite();
            $fromDomain = $site?->getApexDomain() ?? $fallbackHost;
            $from = $this->mailFrom !== '' ? $this->mailFrom : 'noreply@' . $fromDomain;
            $message = (new Email())->to(...$recipients);
            if ($email !== null) {
                $message->replyTo($email);
            }
            if ('en' === $lead->getLocale()) {
                $cityName = trim((string) ($city->getNameNomEn() ?: $city->getNameNomUk()));
                $message
                    ->from(new Address($from, $site?->getBrandNameEn() ?: ($site?->getName() ?? 'Requests')))
                    ->subject(sprintf('%s from %s: %s', self::EN_PREFIX[$subjectPrefix] ?? 'New request', $city->getHost(), $subjectPhone) . ($cityName !== '' ? ' (' . $cityName . ')' : ''))
                    ->text(self::englishBody($lead, $city->getHost()));
            } else {
                $cityName = $city->getNameNomUk();
                $message
                    ->from(new Address($from, $site?->getName() ?? 'Заявки'))
                    ->subject(sprintf('%s з %s: %s', $subjectPrefix, $city->getHost(), $subjectPhone) . ($cityName !== '' ? ' (' . $cityName . ')' : ''))
                    ->text(sprintf(
                        ($email !== null ? 'Email: ' . $email . "\n" : '') . "Телефон: %s\nІм'я: %s\n" . self::extraLines($lead) . "Повідомлення:\n%s\n\nДжерело: %s\nСторінка: %s\nМісто: %s",
                        $lead->getPhone() !== '' ? $lead->getPhone() : '-',
                        $lead->getName() ?? '-',
                        $lead->getMessage() ?? '-',
                        LeadAttribution::summary($lead),
                        self::pageLink($lead, $city->getHost()),
                        $city->getHost(),
                    ));
            }
            $this->mailer->send($message);
        } catch (\Throwable $e) {
            // заявка вже в БД (черга в адмінці) - мейл лише дублює
            $this->logger->error('Не вдалося надіслати мейл заявки: ' . $e->getMessage(), ['lead_id' => $lead->getId()]);
        }
    }

    /** Рядки лідгену (послуга, місто/ZIP, терміни, власник, згода, звідки): лише заповнені; % екрануються для sprintf */
    private static function extraLines(ServiceLead $lead): string
    {
        $rows = [
            'Послуга' => $lead->getService(),
            'Місто/ZIP' => $lead->getTownZip(),
            'Терміни' => $lead->getTimeline(),
            'Власник житла' => $lead->getOwnerOccupied() === null ? null : ($lead->getOwnerOccupied() ? 'так' : 'ні'),
            'Згода на передачу контакту' => $lead->isConsent() ? 'так' : null,
            'Звідки' => $lead->getContext(),
        ];
        $out = '';
        foreach ($rows as $label => $value) {
            if ($value !== null) {
                $out .= $label . ': ' . str_replace('%', '%%', $value) . "\n";
            }
        }

        return $out;
    }

    /** Англійське тіло листа: лише заповнені рядки (без «Phone: -» у формі без телефону), дані відвідувача — як є */
    private static function englishBody(ServiceLead $lead, string $host): string
    {
        $owner = $lead->getOwnerOccupied();
        $rows = [
            'Email' => $lead->getEmail(),
            'Phone' => $lead->getPhone() !== '' ? $lead->getPhone() : null,
            'Name' => $lead->getName(),
            'Service' => $lead->getService(),
            'Town or ZIP' => $lead->getTownZip(),
            'Timeline' => $lead->getTimeline(),
            'Homeowner' => $owner === null ? null : ($owner ? 'yes' : 'no'),
            'Consent to share contact' => $lead->isConsent() ? 'yes' : null,
            'Context' => $lead->getContext(),
        ];
        $out = '';
        foreach ($rows as $label => $value) {
            if ($value !== null && $value !== '') {
                $out .= $label . ': ' . $value . "\n";
            }
        }

        return $out . "Message:\n" . ($lead->getMessage() ?? '-') . "\n\nSource: " . LeadAttribution::summary($lead, 'en')
            . "\nPage: " . self::pageLink($lead, $host) . "\nSite: " . $host;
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

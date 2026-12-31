<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\ServiceCity;
use App\Entity\ServiceLead;
use App\Entity\ServiceSite;
use App\ServiceSite\LeadAttribution;
use App\ServiceSite\LeadNotifier;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * Лист про заявку мовою заявки (12.12.2026, roofing5): заявка з англійського сайту (locale en) іде американській
 * компанії — увесь лист англійською (українські тема й мітки потрапляли в спам); uk/ru — байт у байт як раніше.
 * Дія → результат: notify() з фейковим MailerInterface → тема, тіло, From, Reply-To надісланого листа.
 */
final class LeadNotifierTest extends TestCase
{
    /** @var list<Email> */
    private array $sent = [];

    private function notifier(): LeadNotifier
    {
        $sent = &$this->sent;
        $mailer = new class($sent) implements MailerInterface {
            /** @param list<Email> $sent */
            public function __construct(private array &$sent)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                \assert($message instanceof Email);
                $this->sent[] = $message;
            }
        };

        return new LeadNotifier($mailer, new NullLogger());
    }

    private static function city(string $host, string $nameUk, ?string $nameEn, ?string $brandEn = null): ServiceCity
    {
        $site = (new ServiceSite())->setName('Needham Roofing')->setApexDomain($host)->setBrandNameEn($brandEn);

        return (new ServiceCity())->setSite($site)->setHost($host)->setNameNomUk($nameUk)->setNameNomEn($nameEn)
            ->setLeadEmails('sat@luxsite.agency, office@ubrothersconstruction.com');
    }

    private static function contentLead(ServiceCity $city, string $locale): ServiceLead
    {
        return (new ServiceLead())->setCity($city)->setLocale($locale)->setEmail('jane@example.com')->setName('Jane Doe')
            ->setService('Roof repair')->setTownZip('02492')->setTimeline('1-3 months')->setOwnerOccupied(true)
            ->setConsent(true)->setContext('roof-repair')->setMessage('Leak over the porch')->setPageUrl('/roof-repair/');
    }

    private function only(): Email
    {
        self::assertCount(1, $this->sent, 'рівно один лист');

        return $this->sent[0];
    }

    public function testEnglishContentLeadSendsWholeMailInEnglish(): void
    {
        $city = self::city('roofingneedham.com', 'Needham', 'Needham', 'Needham Roof Service');
        $this->notifier()->notify(self::contentLead($city, 'en'), 'Повідомлення', 'roofingneedham.com');

        $mail = $this->only();
        self::assertSame('New message from roofingneedham.com: jane@example.com (Needham)', $mail->getSubject());
        self::assertSame('Needham Roof Service', $mail->getFrom()[0]->getName(), 'From name — бренд');
        self::assertSame('noreply@roofingneedham.com', $mail->getFrom()[0]->getAddress());
        self::assertSame('jane@example.com', $mail->getReplyTo()[0]->getAddress(), 'Reply-To — відвідувач');
        self::assertSame(['sat@luxsite.agency', 'office@ubrothersconstruction.com'], array_map(static fn ($a) => $a->getAddress(), $mail->getTo()));
        self::assertSame(
            "Email: jane@example.com\nName: Jane Doe\nService: Roof repair\nTown or ZIP: 02492\nTimeline: 1-3 months\n"
            . "Homeowner: yes\nConsent to share contact: yes\nContext: roof-repair\nMessage:\nLeak over the porch\n\n"
            . "Source: direct visit\nPage: https://roofingneedham.com/roof-repair/\nSite: roofingneedham.com",
            $mail->getTextBody(),
        );
        foreach ([$mail->getSubject(), $mail->getTextBody(), $mail->getFrom()[0]->getName()] as $part) {
            self::assertDoesNotMatchRegularExpression('/\p{Cyrillic}/u', (string) $part, 'жодної кирилиці в англійському листі');
        }
    }

    public function testEnglishLeadKeepsVisitorTextAndMapsEveryPrefix(): void
    {
        $city = self::city('roofingneedham.com', 'Нідем', null);
        $lead = self::contentLead($city, 'en')->setMessage('Дах тече')->setOwnerOccupied(false)->setReferrer('https://www.google.com/search?q=roof');
        $this->notifier()->notify($lead, 'Заявка', 'roofingneedham.com');
        $this->notifier()->notify($lead, 'Заявка з калькулятора', 'roofingneedham.com');

        self::assertCount(2, $this->sent);
        self::assertSame('New request from roofingneedham.com: jane@example.com (Нідем)', $this->sent[0]->getSubject(), 'без name_nom_en — фолбек на uk');
        self::assertStringStartsWith('Calculator request from ', (string) $this->sent[1]->getSubject());
        $body = (string) $this->sent[0]->getTextBody();
        self::assertStringContainsString("Message:\nДах тече\n", $body, 'текст відвідувача як є');
        self::assertStringContainsString("Homeowner: no\n", $body);
        self::assertStringContainsString("Source: referral from www.google.com\n", $body);
        self::assertSame('Needham Roofing', $this->sent[0]->getFrom()[0]->getName(), 'без brand_name_en — назва сайту');
    }

    public function testEnglishLeadWithoutCityNameHasNoEmptyParentheses(): void
    {
        $this->notifier()->notify(self::contentLead(self::city('roofingneedham.com', '', ''), 'en'), 'Повідомлення', 'roofingneedham.com');
        self::assertSame('New message from roofingneedham.com: jane@example.com', $this->only()->getSubject());
    }

    public function testUkrainianLeadIsUnchanged(): void
    {
        $site = (new ServiceSite())->setName('Електрики')->setApexDomain('elektryky.com.ua');
        $city = (new ServiceCity())->setSite($site)->setHost('elektryky.com.ua')->setNameNomUk('Київ')->setLeadEmails('a@example.com');
        $lead = (new ServiceLead())->setCity($city)->setPhone('+380 67 123 45 67')->setName('Олег')->setMessage('Розетка')
            ->setPageUrl('/rozetky/')->setUtmSource('google')->setUtmMedium('cpc');
        $this->notifier()->notify($lead, 'Заявка', 'elektryky.com.ua');

        $mail = $this->only();
        self::assertSame('Заявка з elektryky.com.ua: +380 67 123 45 67 (Київ)', $mail->getSubject());
        self::assertSame('Електрики', $mail->getFrom()[0]->getName());
        self::assertSame("Телефон: +380 67 123 45 67\nІм'я: Олег\nПовідомлення:\nРозетка\n\nДжерело: google / cpc\nСторінка: https://elektryky.com.ua/rozetky/\nМісто: elektryky.com.ua", $mail->getTextBody());
        self::assertSame([], $mail->getReplyTo());
    }

    public function testUkrainianContentLeadIsUnchanged(): void
    {
        $city = self::city('example.com.ua', 'Львів', null);
        $this->notifier()->notify(self::contentLead($city, 'uk')->setOwnerOccupied(false), 'Повідомлення', 'example.com.ua');

        $mail = $this->only();
        self::assertSame('Повідомлення з example.com.ua: jane@example.com (Львів)', $mail->getSubject());
        self::assertSame(
            "Email: jane@example.com\nТелефон: -\nІм'я: Jane Doe\nПослуга: Roof repair\nМісто/ZIP: 02492\nТерміни: 1-3 months\n"
            . "Власник житла: ні\nЗгода на передачу контакту: так\nЗвідки: roof-repair\nПовідомлення:\nLeak over the porch\n\n"
            . "Джерело: прямий захід\nСторінка: https://example.com.ua/roof-repair/\nМісто: example.com.ua",
            $mail->getTextBody(),
        );
    }

    public function testAttributionSummaryLanguage(): void
    {
        $direct = new ServiceLead();
        self::assertSame('прямий захід', LeadAttribution::summary($direct), 'дефолт — як було');
        self::assertSame('direct visit', LeadAttribution::summary($direct, 'en'));
        $ref = (new ServiceLead())->setReferrer('https://bing.com/x');
        self::assertSame('перехід з bing.com', LeadAttribution::summary($ref));
        self::assertSame('referral from bing.com', LeadAttribution::summary($ref, 'en'));
        $utm = (new ServiceLead())->setUtmSource('google')->setUtmMedium('cpc');
        self::assertSame('google / cpc', LeadAttribution::summary($utm, 'en'));
    }
}

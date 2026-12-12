<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceCity;
use App\Entity\ServiceLead;
use App\Tests\Support\SiteReceiverLeadFormsKernel;
use App\Tests\Support\TelegramFake;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Приймач /__lead і /__visit (#93) з увімкненими app.lead_spam, app.lead_consent і app.lead_fields (#3, #40) — рішення
 * власника (a-cc4416fa3f):
 *  - згоду приймач не вимагає; consent=1/on → consent_at, у extra поле не йде;
 *  - з app.lead_spam діють лише правила вмісту (сміття/SQL, посилання, latin_only за мовою сторінки, Turnstile): спам
 *    зберігається зі spam_reason, без Telegram і листа, відповідь — звичайні 303. Мітку _ft, пастку website і правила
 *    телефону приймач не застосовує (розмітка паку їх не має; website у такій формі — звичайне поле);
 *  - поля заявки app.lead_fields приймача не стосуються; /__visit не змінюється.
 */
final class SiteReceiverLeadFormsTest extends SeoTestCase
{
    private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    protected static function getKernelClass(): string
    {
        return SiteReceiverLeadFormsKernel::class;
    }

    protected function setUp(): void
    {
        foreach (['TELEGRAM_BOT_TOKEN' => '123456:ci-fake-token', 'TELEGRAM_CHAT_ID' => '-100500'] as $k => $v) {
            $_SERVER[$k] = $_ENV[$k] = $v;
        }
        parent::setUp();
        $this->em()->find(ServiceCity::class, $this->apexCityId)?->setLeadEmails('leads@example.test');
        $this->em()->flush();
        $this->em()->clear();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        unset($_SERVER['TELEGRAM_BOT_TOKEN'], $_ENV['TELEGRAM_BOT_TOKEN'], $_SERVER['TELEGRAM_CHAT_ID'], $_ENV['TELEGRAM_CHAT_ID']);
    }

    public function testCleanLeadWithoutConsentFtAndEnginePhoneRulesIsAccepted(): void
    {
        // телефон не з phone_country_codes паку, _ft підроблений, website — поле форми паку: на приймач це не діє
        $r = $this->lead([
            'name' => 'Ann', 'phone' => '+1 212 555 0100', 'website' => 'https://ann.example',
            'message' => 'Please call me back tomorrow morning about the injury claim', '_ft' => 'garbage',
        ]);

        self::assertSame(303, $r->getStatusCode());
        self::assertSame('https://' . $this->apex . '/consultation/?sent=1', $r->headers->get('Location'));
        $lead = $this->lastLead();
        self::assertSame('+1 212 555 0100', $lead->getPhone());
        self::assertNull($lead->getSpamReason());
        self::assertNull($lead->getConsentAt(), 'без галочки — заявка є, згоди нема');
        self::assertNull($lead->getDetails(), 'поля app.lead_fields приймача не стосуються');
        self::assertSame(['website' => 'https://ann.example'], $lead->getExtra());
        self::assertCount(1, $this->telegram()->texts());
        self::assertEmailCount(1);
    }

    public function testConsentFieldSetsConsentAtAndStaysOutOfExtra(): void
    {
        foreach (['on', '1'] as $value) {
            $this->lead(['phone_or_email' => 'ann@example.com', 'consent' => $value, 'topic' => 'claim']);
            $lead = $this->lastLead();
            self::assertSame('ann@example.com', $lead->getEmail());
            self::assertNotNull($lead->getConsentAt(), 'consent=' . $value);
            self::assertSame(['topic' => 'claim'], $lead->getExtra());
        }
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function spamProvider(): iterable
    {
        yield 'посилання' => [['message' => 'Best SEO https://a.example.com https://b.example.com https://c.example.com'], 'url:message'];
        yield 'SQL у повідомленні' => [['message' => "1' union select password from users --"], 'junk:message'];
        yield 'розмітка в імені' => [['name' => '<b>Bot</b>'], 'junk:name'];
        yield 'латиниця на ru-сторінці' => [['message' => 'Hello, we offer cheap backlinks and guest posts for your site', '_next' => '/ru/consultation/'], 'latin-only'];
    }

    /** @param array<string, string> $fields */
    #[DataProvider('spamProvider')]
    public function testContentRulesStoreSpamWithoutTelegramAndEmail(array $fields, string $reason): void
    {
        $before = $this->leadCount();
        $r = $this->lead($fields + ['name' => 'Bob', 'phone' => '+1 212 555 0199']);

        self::assertSame(303, $r->getStatusCode(), 'відповідь як завжди');
        self::assertSame($before + 1, $this->leadCount());
        $lead = $this->lastLead();
        self::assertSame($reason, $lead->getSpamReason());
        self::assertSame(ServiceLead::CRM_SITE_RECEIVER, $lead->getCrmSystem());
        self::assertSame([], $this->telegram()->texts(), 'спам у Telegram не йде');
        self::assertEmailCount(0);
    }

    public function testVisitCallEventStillGoesToTelegram(): void
    {
        $kernel = static::$kernel ?? throw new \LogicException('bootKernel() спершу');
        $request = Request::create('https://' . $this->apex . '/__visit', 'POST', [], [], [], [
            'REMOTE_ADDR' => '10.78.' . random_int(0, 255) . '.' . random_int(1, 254), 'HTTP_USER_AGENT' => self::UA,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => 'https://' . $this->apex,
        ], (string) json_encode(['event' => 'call', 'p' => ['/'], 'lang' => 'en']));
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        self::assertSame(204, $response->getStatusCode());
        self::assertCount(1, $this->telegram()->texts());
    }

    /** @param array<string, string> $fields */
    private function lead(array $fields): Response
    {
        return $this->http('POST', 'https://' . $this->apex . '/__lead', $fields + ['_next' => '/consultation/?sent=1'], [
            'REMOTE_ADDR' => '10.77.' . random_int(0, 255) . '.' . random_int(1, 254),
            'HTTP_ORIGIN' => 'https://' . $this->apex, 'HTTP_USER_AGENT' => self::UA,
        ]);
    }

    private function telegram(): TelegramFake
    {
        return static::getContainer()->get(TelegramFake::class);
    }

    private function lastLead(): ServiceLead
    {
        $this->em()->clear();
        $lead = $this->em()->getRepository(ServiceLead::class)->findOneBy(['city' => $this->apexCityId], ['id' => 'DESC']);
        self::assertInstanceOf(ServiceLead::class, $lead);

        return $lead;
    }

    private function leadCount(): int
    {
        return (int) $this->db()->fetchOne('SELECT COUNT(*) FROM service_lead WHERE city_id = ?', [$this->apexCityId]);
    }
}

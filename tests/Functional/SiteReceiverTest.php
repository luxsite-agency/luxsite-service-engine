<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceLead;
use App\Tests\Support\SiteReceiverKernel;
use App\Tests\Support\TelegramFake;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Приймач форм і подій сайту, перенесеного з воркера (app.site_receiver): POST /__lead (форма → Telegram + ServiceLead,
 * 303 на _next свого домену) і POST /__visit (звіт про візит і гарячі події → Telegram, боти відсіюються).
 * Telegram — фейк (tests/Support/TelegramFake.php), повідомлення відправляються після відповіді (kernel.terminate).
 */
final class SiteReceiverTest extends SeoTestCase
{
    private const UA_PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';
    private const UA_DESKTOP = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    protected static function getKernelClass(): string
    {
        return SiteReceiverKernel::class;
    }

    protected function setUp(): void
    {
        foreach (['TELEGRAM_BOT_TOKEN' => '123456:ci-fake-token', 'TELEGRAM_CHAT_ID' => '-100500'] as $k => $v) {
            $_SERVER[$k] = $_ENV[$k] = $v;
        }
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        unset($_SERVER['TELEGRAM_BOT_TOKEN'], $_ENV['TELEGRAM_BOT_TOKEN'], $_SERVER['TELEGRAM_CHAT_ID'], $_ENV['TELEGRAM_CHAT_ID']);
    }

    /** Бриф, тест 3 */
    public function testLeadGoesToTelegramAndDatabaseAndRedirectsToNext(): void
    {
        $before = $this->leadCount();
        $r = $this->lead(['name' => 'Ann Lee', 'phone' => '+1 212 555 0100', 'claim_status' => '', '_next' => '/es/consultation/?sent=1'], [
            'HTTP_USER_AGENT' => self::UA_PHONE, 'HTTP_CF_IPCITY' => 'Brooklyn', 'HTTP_CF_REGION' => 'New York', 'HTTP_CF_IPCOUNTRY' => 'US',
        ]);

        self::assertSame(303, $r->getStatusCode());
        self::assertSame('https://' . $this->apex . '/es/consultation/?sent=1', $r->headers->get('Location'));
        self::assertSame([
            "\u{1F534}\u{1F4DD} CONSULTATION FORM SUBMITTED\nBrooklyn, New York, US · \u{1F1EA}\u{1F1F8} ES · \u{1F4F1} Mobile\nFrom: /es/consultation/\n• Name: Ann Lee\n• Phone: +1 212 555 0100",
        ], $this->telegram()->texts());
        self::assertSame('https://api.telegram.org/bot123456:ci-fake-token/sendMessage', $this->telegram()->sent[0]['url']);
        self::assertSame('-100500', $this->telegram()->sent[0]['json']['chat_id']);
        self::assertTrue($this->telegram()->sent[0]['json']['disable_web_page_preview']);

        self::assertSame($before + 1, $this->leadCount());
        $lead = $this->lastLead();
        self::assertSame('+1 212 555 0100', $lead->getPhone());
        self::assertSame('Ann Lee', $lead->getName());
        self::assertSame('es', $lead->getLocale());
        self::assertSame('/es/consultation/', $lead->getPageUrl());
    }

    public function testContactFormHeaderAndEmailOnlyLead(): void
    {
        $this->lead(['name' => 'Bo', 'phone_or_email' => 'bo@example.test', 'message' => 'Typo on a page', '_next' => '/contact/?sent=1']);

        self::assertSame([
            "\u{1F4DD} WEBSITE CONTACT FORM (site feedback)\nUnknown location · \u{1F1FA}\u{1F1F8} EN · \u{1F4BB} Desktop\nFrom: /contact/\n• Name: Bo\n• Phone/Email: bo@example.test\n• Message: Typo on a page",
        ], $this->telegram()->texts());
        $lead = $this->lastLead();
        self::assertSame('bo@example.test', $lead->getEmail());
        self::assertSame('', $lead->getPhone());
        self::assertSame('Typo on a page', $lead->getMessage());
    }

    /** Р93-1: ліміт 400 символів — лише для тексту Telegram; у БД повідомлення повністю (у textarea форм нема maxlength) */
    public function testLongMessageIsStoredWholeAndShortenedOnlyInTelegram(): void
    {
        $message = str_repeat('I was injured at work and my claim was denied. ', 60) . 'CALL ME AFTER 5 PM';
        self::assertSame(303, $this->lead(['name' => 'Ann', 'phone_or_email' => 'ann@example.test', 'message' => $message])->getStatusCode());

        self::assertSame($message, $this->lastLead()->getMessage());
        self::assertStringEndsWith('• Message: ' . mb_substr($message, 0, 400), $this->telegram()->texts()[0]);
    }

    /** Р93-2: значення, довше за колонку, не губиться — повністю лягає в extra (лист, адмінка) */
    public function testContactLongerThanColumnIsKeptWhole(): void
    {
        $contact = '917-555-0142 or maria.gonzalez@example.test';
        $this->lead(['name' => 'Maria', 'phone_or_email' => $contact]);
        $lead = $this->lastLead();
        self::assertSame(mb_substr($contact, 0, 32), $lead->getPhone());
        self::assertSame(['phone_or_email' => $contact], $lead->getExtra());

        $phone = '+1 212 555 0100 ext. 4521, after 5 PM only';
        $name = str_repeat('Maria del Carmen ', 10) . 'Gonzalez';
        $this->lead(['name' => $name, 'phone' => $phone]);
        self::assertEquals(['name' => $name, 'phone' => $phone], $this->lastLead()->getExtra());

        $this->lead(['name' => 'Ann', 'phone_or_email' => '+1 212 555 0100']);
        self::assertNull($this->lastLead()->getExtra(), 'що вмістилось у колонку, в extra не дублюється');
    }

    /** Р93-4: довільні поля — не більше 30, ім'я обрізається до 40 символів, будь-яке ім'я приймається; поля колонок — завжди */
    public function testExtraFieldsAreBounded(): void
    {
        $fields = ['Дата_травми' => 'вчора', 'Date-of-Injury' => '2026-11-30', 'k' . str_repeat('x', 5000) => 'y'];
        for ($i = 0; $i < 200; ++$i) {
            $fields['field_' . $i] = str_repeat('y', 400);
        }
        $this->lead($fields + ['name' => 'Ann', 'phone' => '+1 212 555 0100']);

        $lead = $this->lastLead();
        self::assertSame('Ann', $lead->getName());
        self::assertSame('+1 212 555 0100', $lead->getPhone());
        $extra = (array) $lead->getExtra();
        self::assertCount(30, $extra);
        self::assertSame('2026-11-30', $extra['Date-of-Injury'] ?? null);
        self::assertSame('вчора', $extra['Дата_травми'] ?? null, 'назва поля не латиницею — значення не губиться');
        self::assertSame('y', $extra['k' . str_repeat('x', 39)] ?? null);
        self::assertSame([], array_filter(array_keys($extra), static fn (string $k): bool => mb_strlen($k) > 40));
    }

    /** Без app.lead_consent і app.lead_spam (#3, #40) приймач як був: consent — звичайне поле в extra, вміст не фільтрується */
    public function testWithoutLeadConsentAndLeadSpamConsentIsExtraAndContentIsNotFiltered(): void
    {
        $this->lead(['name' => '<b>Bob</b>', 'phone' => '+1 212 555 0102', 'consent' => 'on',
            'message' => "Best SEO https://a.example.com https://b.example.com https://c.example.com 1' union select 1 --"]);

        $lead = $this->lastLead();
        self::assertSame('<b>Bob</b>', $lead->getName());
        self::assertNull($lead->getSpamReason());
        self::assertNull($lead->getConsentAt());
        self::assertSame(['consent' => 'on'], $lead->getExtra());
        self::assertCount(1, $this->telegram()->texts());
    }

    /** Бриф, тест 4 */
    public function testHoneypotRedirectsAndSendsNothing(): void
    {
        $before = $this->leadCount();
        $r = $this->lead(['name' => 'Bot', 'phone' => '+1 212 555 0101', '_honey' => 'x']);

        self::assertSame(303, $r->getStatusCode());
        self::assertSame('https://' . $this->apex . '/consultation/?sent=1', $r->headers->get('Location'));
        self::assertSame([], $this->telegram()->sent);
        self::assertSame($before, $this->leadCount());
    }

    /** Бриф, тест 5 */
    public function testForeignOriginIsForbiddenAndSeventhRequestPerMinuteIsLimited(): void
    {
        $r = $this->lead(['name' => 'X', 'phone' => '1'], ['HTTP_ORIGIN' => 'https://evil.example']);
        self::assertSame(403, $r->getStatusCode());
        $r = $this->lead(['name' => 'X', 'phone' => '1'], ['HTTP_ORIGIN' => '', 'HTTP_REFERER' => 'https://' . $this->apex . '.evil.example/consultation/']);
        self::assertSame(403, $r->getStatusCode(), 'Referer чужого хоста з нашим іменем у префіксі');
        $before = $this->leadCount();
        $r = $this->lead(['name' => 'X', 'phone' => '1'], ['HTTP_ORIGIN' => '']);
        self::assertSame(403, $r->getStatusCode(), 'Р93-5: без Origin і без Referer');
        self::assertSame($before, $this->leadCount());
        self::assertSame([], $this->telegram()->sent);
        $r = $this->lead(['name' => 'X', 'phone' => '1'], ['HTTP_ORIGIN' => '', 'HTTP_REFERER' => 'https://' . $this->apex . '/consultation/']);
        self::assertSame(303, $r->getStatusCode(), 'старий браузер без Origin, але зі своїм Referer');
        $sent = \count($this->telegram()->sent);

        $ip = '10.77.' . random_int(0, 255) . '.' . random_int(1, 254);
        for ($i = 1; $i <= 6; ++$i) {
            self::assertSame(303, $this->lead(['name' => 'N' . $i, 'phone' => '+1 212 555 01' . $i], ['REMOTE_ADDR' => $ip])->getStatusCode(), 'запит ' . $i);
        }
        self::assertSame(429, $this->lead(['name' => 'N7', 'phone' => '+1 212 555 0177'], ['REMOTE_ADDR' => $ip])->getStatusCode());
        self::assertCount($sent + 6, $this->telegram()->sent);
    }

    /** Бриф, тест 6: _next лише свій домен (з www чи без), інакше адреса подяки за замовчуванням */
    public function testNextOnlyOwnDomain(): void
    {
        $default = 'https://' . $this->apex . '/consultation/?sent=1';
        foreach ([
            'https://evil.example/' => $default,
            '//evil.example/x' => $default,
            '/\\evil.example/x' => $default,
            'javascript:alert(1)' => $default,
            'https://www.' . $this->apex . '/ru/consultation/?sent=1' => 'https://' . $this->apex . '/ru/consultation/?sent=1',
            'https://' . $this->apex . '/contact/?sent=1' => 'https://' . $this->apex . '/contact/?sent=1',
            '/benefits/' => 'https://' . $this->apex . '/benefits/',
        ] as $next => $location) {
            $r = $this->lead(['name' => 'N', 'phone' => '+1 212 555 0102', '_next' => $next]);
            self::assertSame(303, $r->getStatusCode(), $next);
            self::assertSame($location, $r->headers->get('Location'), $next);
        }
    }

    public function testGetIsNotAllowed(): void
    {
        self::assertSame(405, $this->http('GET', 'https://' . $this->apex . '/__lead')->getStatusCode());
        self::assertSame(405, $this->http('GET', 'https://' . $this->apex . '/__visit')->getStatusCode());
    }

    /** Бриф, тест 7 */
    public function testVisitReportHotEventsAndBots(): void
    {
        $r = $this->visit(['p' => ['/consultation/'], 'lang' => 'en', 'dur' => 120], self::UA_DESKTOP);
        self::assertSame(204, $r->getStatusCode());
        self::assertSame([
            "\u{1F7E2} New visit — Unknown location · \u{1F1FA}\u{1F1F8} EN · \u{1F4BB} Desktop\nIntent: \u{1F525} Looking for a lawyer\n1 views / 1 pages · ~2m · source unknown (no referrer)\n\n • /consultation/",
        ], $this->telegram()->texts());

        self::assertSame(204, $this->visit(['p' => ['/consultation/'], 'lang' => 'en', 'dur' => 120], 'curl/8.5.0')->getStatusCode());
        self::assertSame(204, $this->visit(['p' => ['/consultation/'], 'lang' => 'en'], '')->getStatusCode());
        self::assertCount(1, $this->telegram()->sent, 'curl і порожній UA — боти, у Telegram нічого');

        self::assertSame(204, $this->visit(['event' => 'call', 'p' => ['/benefits/'], 'lang' => 'ru'], self::UA_PHONE)->getStatusCode());
        self::assertSame("\u{1F534}\u{1F4DE} CALL BUTTON TAPPED\nUnknown location · \u{1F1F7}\u{1F1FA} RU · \u{1F4F1} Mobile\nOn page: /benefits/", $this->telegram()->texts()[1]);

        self::assertSame(204, $this->visit(['p' => ['/benefits/'], 'lang' => 'en'], self::UA_DESKTOP, ['HTTP_ORIGIN' => 'https://evil.example'])->getStatusCode());
        self::assertSame(204, $this->visit(['p' => []], self::UA_DESKTOP)->getStatusCode());
        $this->visitRaw('not json', self::UA_DESKTOP);
        self::assertCount(2, $this->telegram()->sent, 'чужий Origin, порожній маршрут і не JSON — нічого');
    }

    /** Р93-6: через /__visit не підробити повідомлення про форму — вона йде лише через /__lead */
    public function testVisitAcceptsOnlyCallEvent(): void
    {
        foreach (['form', 'whatsapp', ['call'], 1] as $event) {
            $r = $this->visit(['event' => $event, 'p' => ['/consultation/'], 'fields' => ['name' => 'Fake', 'phone' => '+1 900 000 0000']], self::UA_DESKTOP);
            self::assertSame(204, $r->getStatusCode());
        }
        self::assertSame([], $this->telegram()->texts());

        $this->visit(['event' => 'call', 'p' => ['/consultation/']], self::UA_DESKTOP);
        self::assertCount(1, $this->telegram()->sent);
    }

    public function testWithoutTelegramSettingsLeadIsStillStored(): void
    {
        $_SERVER['TELEGRAM_CHAT_ID'] = $_ENV['TELEGRAM_CHAT_ID'] = '';
        self::ensureKernelShutdown();
        self::bootKernel();
        $before = $this->leadCount();

        $r = $this->lead(['name' => 'Ann', 'phone' => '+1 212 555 0103']);
        self::assertSame(303, $r->getStatusCode());
        self::assertSame($before + 1, $this->leadCount());
        self::assertSame([], $this->telegram()->sent);
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, string> $server
     */
    private function lead(array $fields, array $server = []): Response
    {
        return $this->http('POST', 'https://' . $this->apex . '/__lead', $fields, $server + [
            'REMOTE_ADDR' => '10.' . random_int(11, 250) . '.' . random_int(0, 255) . '.' . random_int(1, 254),
            'HTTP_ORIGIN' => 'https://' . $this->apex,
            'HTTP_USER_AGENT' => self::UA_DESKTOP,
        ]);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $server
     */
    private function visit(array $body, string $ua, array $server = []): Response
    {
        return $this->visitRaw((string) json_encode($body), $ua, $server);
    }

    /** @param array<string, string> $server */
    private function visitRaw(string $content, string $ua, array $server = []): Response
    {
        $kernel = static::$kernel ?? throw new \LogicException('bootKernel() спершу');
        $request = Request::create('https://' . $this->apex . '/__visit', 'POST', [], [], [], $server + [
            'REMOTE_ADDR' => '10.' . random_int(11, 250) . '.' . random_int(0, 255) . '.' . random_int(1, 254),
            'HTTP_USER_AGENT' => $ua,
            'CONTENT_TYPE' => 'application/json',
        ], $content);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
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

<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceLead;
use App\Tests\Support\SiteReceiverLeadFormsKernel;
use App\Tests\Support\TelegramFake;
use Symfony\Component\HttpFoundation\Request;

/**
 * Приймач /__lead і /__visit (#93) з увімкненими app.lead_spam, app.lead_consent і app.lead_fields (#3, #40): згода,
 * правила спаму й поля заявки на приймач не діють (у нього свої Origin, ліміт, _honey) — заявка без _ft, без згоди, без
 * details, латиницею з посиланнями зберігається як звичайна й іде в Telegram (рішення власника, b-5c1d903f1d).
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
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        unset($_SERVER['TELEGRAM_BOT_TOKEN'], $_ENV['TELEGRAM_BOT_TOKEN'], $_SERVER['TELEGRAM_CHAT_ID'], $_ENV['TELEGRAM_CHAT_ID']);
    }

    public function testReceiverIgnoresConsentSpamRulesAndLeadFields(): void
    {
        $r = $this->http('POST', 'https://' . $this->apex . '/__lead', [
            'name' => '<b>Ann</b>', 'phone' => '+1 212 555 0100',
            'message' => 'Please call me back about https://example.com and www.example.org, thanks a lot',
            '_next' => '/consultation/?sent=1',
        ], ['REMOTE_ADDR' => '10.77.' . random_int(0, 255) . '.' . random_int(1, 254), 'HTTP_ORIGIN' => 'https://' . $this->apex, 'HTTP_USER_AGENT' => self::UA]);

        self::assertSame(303, $r->getStatusCode());
        self::assertSame('https://' . $this->apex . '/consultation/?sent=1', $r->headers->get('Location'));
        $this->em()->clear();
        $lead = $this->em()->getRepository(ServiceLead::class)->findOneBy(['city' => $this->apexCityId], ['id' => 'DESC']);
        self::assertNotNull($lead);
        self::assertSame('+1 212 555 0100', $lead->getPhone());
        self::assertNull($lead->getSpamReason(), 'правила app.lead_spam на приймач не діють');
        self::assertNull($lead->getConsentAt(), 'згоду приймач не вимагає й не записує');
        self::assertNull($lead->getDetails());
        self::assertCount(1, static::getContainer()->get(TelegramFake::class)->texts(), 'заявка пішла в Telegram');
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
        self::assertCount(1, static::getContainer()->get(TelegramFake::class)->texts());
    }
}

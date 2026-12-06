<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\SiteReceiverMailOnlyKernel;
use App\Tests\Support\TelegramFake;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;

/**
 * Канали заявки приймача вмикаються окремо (app.site_receiver: store, telegram, email). Тут telegram: false, email: true:
 * заявка в БД, у Telegram нічого (і візити теж); лист — лише на явно задані адреси міста (lead_emails), не на email міста.
 */
final class SiteReceiverChannelsTest extends SeoTestCase
{
    protected static function getKernelClass(): string
    {
        return SiteReceiverMailOnlyKernel::class;
    }

    protected function setUp(): void
    {
        foreach (['TELEGRAM_BOT_TOKEN' => '123456:ci-fake-token', 'TELEGRAM_CHAT_ID' => '-100500'] as $k => $v) {
            $_SERVER[$k] = $_ENV[$k] = $v;
        }
        parent::setUp();
        $this->db()->executeStatement('UPDATE service_city SET email = ? WHERE id = ?', ['site@example.test', $this->apexCityId]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        unset($_SERVER['TELEGRAM_BOT_TOKEN'], $_ENV['TELEGRAM_BOT_TOKEN'], $_SERVER['TELEGRAM_CHAT_ID'], $_ENV['TELEGRAM_CHAT_ID']);
    }

    public function testTelegramOffMailOnlyToExplicitLeadEmails(): void
    {
        $count = fn (): int => (int) $this->db()->fetchOne('SELECT COUNT(*) FROM service_lead WHERE city_id = ?', [$this->apexCityId]);
        $before = $count();

        self::assertSame(303, $this->lead()->getStatusCode());
        self::assertSame($before + 1, $count(), 'БД увімкнена типово');
        self::assertSame([], $this->telegram()->sent, 'telegram: false');
        self::assertEmailCount(0, null, 'без lead_emails листа нема — email міста не адресат');

        $this->db()->executeStatement('UPDATE service_city SET lead_emails = ? WHERE id = ?', ['office@example.test', $this->apexCityId]);
        self::assertSame(303, $this->lead()->getStatusCode());
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame('office@example.test', $mail->getTo()[0]->getAddress());

        $kernel = static::$kernel ?? throw new \LogicException('kernel');
        $request = \Symfony\Component\HttpFoundation\Request::create('https://' . $this->apex . '/__visit', 'POST', [], [], [], [
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0', 'CONTENT_TYPE' => 'application/json',
        ], (string) json_encode(['p' => ['/consultation/'], 'lang' => 'en', 'dur' => 60]));
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        self::assertSame(204, $response->getStatusCode());
        self::assertSame([], $this->telegram()->sent, 'візити теж лише в Telegram — вимкнено');
    }

    /** Р93-1: у листі повідомлення теж повністю */
    public function testLongMessageIsMailedWhole(): void
    {
        $this->db()->executeStatement('UPDATE service_city SET lead_emails = ? WHERE id = ?', ['office@example.test', $this->apexCityId]);
        $message = str_repeat('My employer has no insurance and refuses to pay. ', 60) . 'CALL ME AFTER 5 PM';
        self::assertSame(303, $this->lead(['message' => $message])->getStatusCode());

        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertStringContainsString($message, (string) $mail->getTextBody());
    }

    /** @param array<string, string> $fields */
    private function lead(array $fields = []): Response
    {
        return $this->http('POST', 'https://' . $this->apex . '/__lead', $fields + ['name' => 'Ann', 'phone' => '+1 212 555 0104', 'message' => 'Hi'], [
            'REMOTE_ADDR' => '10.' . random_int(11, 250) . '.' . random_int(0, 255) . '.' . random_int(1, 254),
            'HTTP_ORIGIN' => 'https://' . $this->apex,
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0',
        ]);
    }

    private function telegram(): TelegramFake
    {
        return static::getContainer()->get(TelegramFake::class);
    }
}

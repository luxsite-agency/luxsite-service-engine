<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\SiteReceiverKernel;
use App\Tests\Support\SiteReceiverMailOnlyKernel;
use App\Tests\Support\SiteReceiverNoStoreKernel;
use App\Tests\Support\TelegramFake;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;

/**
 * Р93-3: «надіслано» людина бачить, лише коли заявку прийняв хоча б один канал. Запис у БД тут не вдається по-справжньому
 * (таблицю заявок перейменовано на час запиту); далі — лист, далі Telegram, і без жодного — 503 з телефоном сайту.
 */
final class SiteReceiverFailureTest extends SeoTestCase
{
    /** @var class-string<\App\Kernel> */
    private static string $kernelFor = SiteReceiverKernel::class;

    private const MESSAGE = 'CALL ME AFTER 5 PM';

    protected static function getKernelClass(): string
    {
        return self::$kernelFor;
    }

    protected function tearDown(): void
    {
        // невдалий flush закриває EntityManager — прибирає фікстуру свіже ядро
        self::ensureKernelShutdown();
        self::bootKernel();
        parent::tearDown();
        $this->env(['TELEGRAM_BOT_TOKEN' => null, 'TELEGRAM_CHAT_ID' => null]);
        self::$kernelFor = SiteReceiverKernel::class;
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function languages(): iterable
    {
        yield 'en' => ['/consultation/?sent=1', 'en', 'Your request was not sent'];
        yield 'es' => ['/es/consultation/?sent=1', 'es', 'Su solicitud no se envió'];
        yield 'ru' => ['/ru/consultation/?sent=1', 'ru', 'Заявка не отправлена'];
    }

    #[DataProvider('languages')]
    public function testNoChannelAcceptedShowsErrorWithPhone(string $next, string $lang, string $title): void
    {
        $this->db()->executeStatement('UPDATE service_city SET phone = ? WHERE id = ?', ['+1 (212) 555-0199', $this->apexCityId]);
        $r = $this->leadWithBrokenTable(['_next' => $next]);

        self::assertSame(503, $r->getStatusCode());
        self::assertNull($r->headers->get('Location'));
        self::assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $html = (string) $r->getContent();
        self::assertStringContainsString('<html lang="' . $lang . '">', $html);
        self::assertStringContainsString($title, $html);
        self::assertStringContainsString('<a href="tel:+12125550199">+1 (212) 555-0199</a>', $html);
        self::assertStringNotContainsString('<!--', $html);
    }

    public function testTelegramDeliversWholeLeadWhenDatabaseFails(): void
    {
        $this->reboot(SiteReceiverKernel::class, ['TELEGRAM_BOT_TOKEN' => '123456:ci-fake-token', 'TELEGRAM_CHAT_ID' => '-100500']);
        $message = str_repeat('My claim was denied. ', 250) . self::MESSAGE;
        $r = $this->leadWithBrokenTable(['message' => $message]);

        self::assertSame(303, $r->getStatusCode());
        $texts = $this->telegram()->texts();
        self::assertCount(2, $texts, 'довша за одне повідомлення Telegram — двома');
        self::assertStringContainsString('CONSULTATION FORM SUBMITTED', $texts[0]);
        self::assertStringContainsString($message, implode('', $texts), 'єдиний канал отримує повідомлення повністю, без межі 400');
    }

    public function testTelegramRefusalIsNotReportedAsSent(): void
    {
        $this->reboot(SiteReceiverKernel::class, ['TELEGRAM_BOT_TOKEN' => '123456:ci-fake-token', 'TELEGRAM_CHAT_ID' => '-100500']);
        $this->telegram()->fail = true;

        self::assertSame(503, $this->leadWithBrokenTable()->getStatusCode());
    }

    public function testOnlyTelegramChannelRefused(): void
    {
        $this->reboot(SiteReceiverNoStoreKernel::class, ['TELEGRAM_BOT_TOKEN' => '123456:ci-fake-token', 'TELEGRAM_CHAT_ID' => '-100500']);
        $this->telegram()->fail = true;

        self::assertSame(503, $this->lead()->getStatusCode());
    }

    public function testMailDeliversLeadWhenDatabaseFails(): void
    {
        $this->reboot(SiteReceiverMailOnlyKernel::class);
        $this->db()->executeStatement('UPDATE service_city SET lead_emails = ? WHERE id = ?', ['office@example.test', $this->apexCityId]);

        self::assertSame(303, $this->leadWithBrokenTable(['message' => self::MESSAGE])->getStatusCode());
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertStringContainsString(self::MESSAGE, (string) $mail->getTextBody());
    }

    public function testMailFailureIsNotReportedAsSent(): void
    {
        $dsn = $_SERVER['MAILER_DSN'] ?? $_ENV['MAILER_DSN'] ?? 'null://null';
        try {
            $this->reboot(SiteReceiverMailOnlyKernel::class, ['MAILER_DSN' => 'smtp://127.0.0.1:1']);
            $this->db()->executeStatement('UPDATE service_city SET lead_emails = ? WHERE id = ?', ['office@example.test', $this->apexCityId]);

            self::assertSame(303, $this->lead()->getStatusCode(), 'лист не пішов, але заявка в БД');
            self::assertSame(503, $this->leadWithBrokenTable()->getStatusCode(), 'ні БД, ні листа');
        } finally {
            $this->env(['MAILER_DSN' => $dsn]);
        }
    }

    /** @param array<string, string> $fields */
    private function leadWithBrokenTable(array $fields = []): Response
    {
        $db = $this->db();
        $db->executeStatement('RENAME TABLE service_lead TO service_lead_off');
        try {
            return $this->lead($fields);
        } finally {
            $db->executeStatement('RENAME TABLE service_lead_off TO service_lead');
        }
    }

    /** @param array<string, string> $fields */
    private function lead(array $fields = []): Response
    {
        return $this->http('POST', 'https://' . $this->apex . '/__lead', $fields + ['name' => 'Ann', 'phone' => '+1 212 555 0100'], [
            'REMOTE_ADDR' => '10.' . random_int(11, 250) . '.' . random_int(0, 255) . '.' . random_int(1, 254),
            'HTTP_ORIGIN' => 'https://' . $this->apex,
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0',
        ]);
    }

    /**
     * @param class-string<\App\Kernel> $kernel
     * @param array<string, string>     $env
     */
    private function reboot(string $kernel, array $env = []): void
    {
        $this->env($env);
        self::ensureKernelShutdown();
        self::$kernelFor = $kernel;
        self::$class = null;
        self::bootKernel();
    }

    /** @param array<string, string|null> $env */
    private function env(array $env): void
    {
        foreach ($env as $k => $v) {
            if ($v === null) {
                unset($_SERVER[$k], $_ENV[$k]);
            } else {
                $_SERVER[$k] = $_ENV[$k] = $v;
            }
        }
    }

    private function telegram(): TelegramFake
    {
        return static::getContainer()->get(TelegramFake::class);
    }
}

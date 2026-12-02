<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\SiteReceiverNoStoreKernel;
use App\Tests\Support\TelegramFake;

/** app.site_receiver.store: false — заявка лише в Telegram, у БД нічого */
final class SiteReceiverNoStoreTest extends SeoTestCase
{
    protected static function getKernelClass(): string
    {
        return SiteReceiverNoStoreKernel::class;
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

    public function testLeadGoesOnlyToTelegram(): void
    {
        $count = fn (): int => (int) $this->db()->fetchOne('SELECT COUNT(*) FROM service_lead WHERE city_id = ?', [$this->apexCityId]);
        $before = $count();
        $r = $this->http('POST', 'https://' . $this->apex . '/__lead', ['name' => 'Ann', 'phone' => '+1 212 555 0105'], [
            'REMOTE_ADDR' => '10.' . random_int(11, 250) . '.' . random_int(0, 255) . '.' . random_int(1, 254),
            'HTTP_ORIGIN' => 'https://' . $this->apex,
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0',
        ]);
        self::assertSame(303, $r->getStatusCode());
        self::assertSame($before, $count());
        self::assertCount(1, static::getContainer()->get(TelegramFake::class)->sent);
    }
}

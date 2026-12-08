<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceLead;
use App\Tests\Support\SiteReceiverCrmKernel;
use App\Tests\Support\TelegramFake;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Р93-7: заявку приймача крон app:crm:sync не бере в CRM сайту, заявку звичайної форми — бере, як і раніше */
final class SiteReceiverCrmSyncTest extends SeoTestCase
{
    protected static function getKernelClass(): string
    {
        return SiteReceiverCrmKernel::class;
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

    public function testCronSkipsReceiverLeadAndSendsOrdinaryOne(): void
    {
        $this->db()->executeStatement('UPDATE service_lead SET processed = 1');
        $r = $this->http('POST', 'https://' . $this->apex . '/__lead', ['name' => 'Ann', 'phone' => '+1 212 555 0100'], [
            'HTTP_ORIGIN' => 'https://' . $this->apex,
            'REMOTE_ADDR' => '10.' . random_int(11, 250) . '.' . random_int(0, 255) . '.' . random_int(1, 254),
        ]);
        self::assertSame(303, $r->getStatusCode());
        $fake = static::getContainer()->get(TelegramFake::class);
        self::assertCount(1, $fake->sent, 'повідомлення приймача');

        $this->sync();
        self::assertCount(1, $fake->sent, "друге повідомлення про ту саму заявку:\n" . implode("\n---\n", $fake->texts()));

        $this->em()->persist((new ServiceLead())->setCity($this->city($this->apexCityId))->setPhone('+380501112233')->setName('Форма рушія'));
        $this->em()->flush();
        $this->sync();
        self::assertCount(2, $fake->sent);
        self::assertStringContainsString('380501112233', (string) preg_replace('/\D/', '', $fake->texts()[1]));
    }

    private function sync(): void
    {
        $this->db()->executeStatement('UPDATE service_lead SET created_at = DATE_SUB(NOW(), INTERVAL 10 MINUTE) WHERE city_id = ?', [$this->apexCityId]);
        (new CommandTester((new Application(static::$kernel ?? throw new \LogicException('kernel')))->find('app:crm:sync')))->execute([]);
    }
}

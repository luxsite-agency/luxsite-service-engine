<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceLead;
use App\ServiceSite\LeadDispatcher;
use Symfony\Component\HttpFoundation\Request;

/**
 * Людина не чекає поштового сервера: на момент відповіді POST /lead заявка в БД, листа ще нема; лист іде на kernel.terminate
 * і рівно один.
 */
class LeadAfterResponseTest extends SeoTestCase
{
    public function testThankYouComesBeforeTheMail(): void
    {
        $this->db()->executeStatement('UPDATE service_city SET lead_emails = ? WHERE id = ?', ['sales@example.test', $this->apexCityId]);
        $base = 'https://' . $this->apex;
        $page = $this->http('GET', $base . '/contacts/');
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', (string) $page->getContent(), $m));

        $cookies = [];
        foreach ($page->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = (string) $cookie->getValue();
        }
        $phone = '+380 67 ' . random_int(100, 999) . ' ' . random_int(10, 99) . ' 45';
        $request = Request::create($base . '/lead', 'POST', ['_token' => html_entity_decode($m[1]), 'phone' => $phone], $cookies, [], [
            'REMOTE_ADDR' => '10.' . random_int(11, 250) . '.' . random_int(0, 255) . '.' . random_int(1, 254),
            'HTTP_REFERER' => $base . '/contacts/',
        ]);
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $response = $kernel->handle($request);

        self::assertSame('/thank-you/?src=form', $response->headers->get('Location'));
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM service_lead WHERE phone = ?', [$phone]), 'заявка вже в БД');
        self::assertEmailCount(0, null, 'до відповіді листа нема');

        $kernel->terminate($request, $response);
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertNotNull($mail);
        self::assertEmailAddressContains($mail, 'To', 'sales@example.test');
        self::assertEmailTextBodyContains($mail, $phone);

        self::getContainer()->get(LeadDispatcher::class)->flush();
        self::assertEmailCount(1, null, 'черга порожня: повторного листа нема');
        self::assertInstanceOf(ServiceLead::class, $this->em()->getRepository(ServiceLead::class)->findOneBy(['phone' => $phone]));
    }
}

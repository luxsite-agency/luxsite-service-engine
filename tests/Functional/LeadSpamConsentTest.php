<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceCity;
use App\Entity\ServiceLead;
use App\ServiceSite\LeadSpamGuard;
use App\Tests\Support\LeadSpamConsentKernel;
use App\Tests\Support\RecordingCrm;
use Symfony\Component\HttpFoundation\Response;

/**
 * Згода (app.lead_consent) і захист форм (app.lead_spam) разом, рев'ю PR #115:
 *  - заявка-спам зберігає consent_at, якщо галочка була (правила спаму перевіряються раніше за згоду);
 *  - «Не спам» для заявки без згоди — відмова з поясненням, заявка лишається в спамі, у лист і CRM не йде;
 *    заявка приймача /__lead згоди не вимагає (рішення власника), тож її «Не спам» відпускає;
 *  - посилання «Не спам» рендериться і в списку, і в перегляді заявки (CSRF-токен з локатора контролера).
 */
final class LeadSpamConsentTest extends SeoTestCase
{
    private const string LATIN = 'We need a quote for weekly office cleaning, 200 sqm, Kyiv center. Please call.';

    protected static function getKernelClass(): string
    {
        return LeadSpamConsentKernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();
        RecordingCrm::$pushed = [];
        $em = $this->em();
        $em->find(ServiceCity::class, $this->apexCityId)?->setLeadEmails('leads@example.test');
        $em->flush();
        $em->clear();
    }

    public function testSpamWithConsentKeepsItAndNotSpamFromDetailPageReleasesLead(): void
    {
        $this->post(['name' => 'Хибний спам', 'message' => self::LATIN, 'consent' => '1']);
        $lead = $this->lastLead();
        self::assertSame('latin-only', $lead->getSpamReason());
        self::assertNotNull($lead->getConsentAt(), 'галочка була — consent_at і в спам-записі');

        $url = $this->notSpamUrl($lead, detail: true);
        self::assertTrue($this->http('GET', $url)->isRedirect());
        $fixed = $this->find($lead);
        self::assertNull($fixed->getSpamReason());
        self::assertSame([$lead->getId()], RecordingCrm::$pushed);
        self::assertEmailCount(1);
    }

    public function testNotSpamWithoutConsentIsRefused(): void
    {
        $this->post(['name' => 'Без згоди', 'message' => self::LATIN]);
        $lead = $this->lastLead();
        self::assertSame('latin-only', $lead->getSpamReason());
        self::assertNull($lead->getConsentAt());

        $url = $this->notSpamUrl($lead, detail: false);
        self::assertTrue($this->http('GET', $url)->isRedirect());
        self::assertSame('latin-only', $this->find($lead)->getSpamReason(), 'лишається в спамі');
        self::assertSame([], RecordingCrm::$pushed, 'у CRM не пішла');
        self::assertEmailCount(0);
        $index = (string) $this->http('GET', 'https://' . $this->adminHost . '/admin/service-lead')->getContent();
        self::assertStringContainsString('без згоди на обробку персональних даних', html_entity_decode($index, \ENT_QUOTES));
    }

    public function testReceiverSpamWithoutConsentCanBeReleased(): void
    {
        $r = $this->http('POST', 'https://' . $this->apex . '/__lead', ['name' => 'Ann', 'phone' => '+1 212 555 0100', 'message' => "1' union select password from users"], [
            'REMOTE_ADDR' => $this->ip(), 'HTTP_ORIGIN' => 'https://' . $this->apex,
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36',
        ]);
        self::assertSame(303, $r->getStatusCode());
        $lead = $this->lastLead();
        self::assertSame('junk:message', $lead->getSpamReason());
        self::assertNull($lead->getConsentAt());

        self::assertTrue($this->http('GET', $this->notSpamUrl($lead, detail: false))->isRedirect());
        self::assertNull($this->find($lead)->getSpamReason(), 'приймач згоди не вимагає — «Не спам» відпускає');
    }

    private function notSpamUrl(ServiceLead $lead, bool $detail): string
    {
        $this->login($this->adminHost, $this->moderatorEmail, $this->password);
        $page = $detail
            ? 'https://' . $this->adminHost . '/admin/service-lead/' . $lead->getId()
            : 'https://' . $this->adminHost . '/admin/service-lead?filters[city][comparison]=%3D&filters[city][value]=' . $this->apexCityId;
        $r = $this->http('GET', $page);
        self::assertSame(200, $r->getStatusCode(), $page);
        self::assertSame(1, preg_match('~href="([^"]*/admin/service-lead/' . $lead->getId() . '/not-spam\?[^"]*)"~', (string) $r->getContent(), $m), 'посилання «Не спам»');

        return html_entity_decode($m[1]);
    }

    /** @param array<string, string> $fields */
    private function post(array $fields): Response
    {
        $page = (string) $this->http('GET', 'https://' . $this->apex . '/contacts/')->getContent();
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', $page, $m));

        return $this->http('POST', 'https://' . $this->apex . '/lead', $fields + [
            '_token' => html_entity_decode($m[1]), 'phone' => '+380 67 ' . random_int(100, 999) . ' 33 44',
            '_ft' => static::getContainer()->get(LeadSpamGuard::class)->formToken(time() - 30),
        ], ['REMOTE_ADDR' => $this->ip(), 'HTTP_REFERER' => 'https://' . $this->apex . '/contacts/']);
    }

    private function ip(): string
    {
        return '10.' . random_int(40, 99) . '.' . random_int(0, 255) . '.' . random_int(1, 254);
    }

    private function find(ServiceLead $lead): ServiceLead
    {
        $this->em()->clear();
        $found = $this->em()->find(ServiceLead::class, $lead->getId());
        self::assertNotNull($found);

        return $found;
    }

    private function lastLead(): ServiceLead
    {
        $this->em()->clear();
        $lead = $this->em()->getRepository(ServiceLead::class)->findOneBy(['city' => $this->apexCityId], ['id' => 'DESC']);
        self::assertInstanceOf(ServiceLead::class, $lead);

        return $lead;
    }
}

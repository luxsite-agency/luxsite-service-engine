<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceCalcType;
use App\Entity\ServiceCity;
use App\Entity\ServiceItem;
use App\Entity\ServiceLead;
use App\Entity\ServicePrice;
use App\Entity\ServiceSite;
use App\Tests\Support\CalcMiniPage;
use App\Tests\Support\LeadFormsKernel;
use Symfony\Component\HttpFoundation\Response;

/**
 * Можливості форм заявки разом (LeadFormsKernel): поля заявки app.lead_fields (select зі списку, дата, обов'язковий
 * маршрут) і довільні поля app.lead.extra_fields (#80) в одній заявці — у БД, листі; згода app.lead_consent у формі
 * заявки, калькуляторі за прайсом і за площею: без галочки заявки нема, з нею — consent_at.
 */
final class LeadFormsTest extends SeoTestCase
{
    use CalcMiniPage;

    protected static function getKernelClass(): string
    {
        return LeadFormsKernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $em = $this->em();
        $em->find(ServiceCity::class, $this->apexCityId)?->setLeadEmails('leads@example.test');
        $em->flush();
        $em->clear();
    }

    public function testLeadFieldsExtraFieldsAndConsentInOneLead(): void
    {
        $html = (string) $this->http('GET', 'https://' . $this->apex . '/contacts/')->getContent();
        self::assertStringContainsString('name="details[route]"', $html);
        self::assertStringContainsString('name="details[time]"', $html);
        self::assertMatchesRegularExpression('/<input[^>]+type="date"[^>]+name="details\[date\]"|name="details\[date\]"[^>]+type="date"/', $html);
        self::assertStringContainsString('name="consent"', $html);
        self::assertSame(1, preg_match('~<form[^>]*action="/lead"[^>]*>.*?name="_token" value="([^"]+)"~s', $html, $m));
        $token = html_entity_decode($m[1]);
        $date = (new \DateTimeImmutable('today +2 days'))->format('Y-m-d');
        $fields = ['_token' => $token, 'details' => ['route' => 'Київ - Львів', 'time' => 'evening', 'date' => $date], 'address' => 'вул. Шевченка, 1'];

        // без згоди — назад на форму, заявки нема
        $r = $this->post('/lead', $fields + ['phone' => '+380670001181']);
        self::assertStringNotContainsString('thank-you', (string) $r->headers->get('Location'));
        self::assertNull($this->lead('+380670001181'));

        // обов'язкове поле порожнє — 302 назад на форму з повідомленням, заявки нема (не 422 — рішення власника)
        $r = $this->post('/lead', ['details' => ['route' => ''] + $fields['details']] + $fields + ['phone' => '+380670001182', 'consent' => '1']);
        self::assertSame(302, $r->getStatusCode());
        self::assertSame('/contacts/', $r->headers->get('Location'));
        self::assertNull($this->lead('+380670001182'));
        self::assertStringContainsString("Заповніть обов'язкові поля форми", html_entity_decode((string) $this->http('GET', 'https://' . $this->apex . '/contacts/')->getContent(), \ENT_QUOTES));

        // повна форма: поля паку, довільне поле, згода
        $r = $this->post('/lead', $fields + ['phone' => '+380670001183', 'consent' => '1']);
        self::assertStringContainsString('thank-you', (string) $r->headers->get('Location'));
        $lead = $this->lead('+380670001183');
        self::assertNotNull($lead);
        self::assertEquals(['route' => 'Київ - Львів', 'time' => 'Вечір', 'date' => $date], $lead->getDetails(), 'JSON-колонка MySQL порядок ключів не зберігає');
        self::assertSame(['address' => 'вул. Шевченка, 1'], $lead->getExtra());
        self::assertNotNull($lead->getConsentAt());
        self::assertStringContainsString('Час: Вечір', (string) $lead->getMessage());

        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertNotNull($mail);
        self::assertEmailTextBodyContains($mail, 'Маршрут: Київ - Львів');
        self::assertEmailTextBodyContains($mail, 'Адреса: вул. Шевченка, 1');
        self::assertEmailTextBodyContains($mail, 'Згода на обробку персональних даних: так');

        // адмінка: поля форми в списку, довільні поля й час згоди в перегляді заявки
        $this->login($this->adminHost, $this->moderatorEmail, $this->password);
        $index = (string) $this->http('GET', 'https://' . $this->adminHost . '/admin/service-lead?filters[city][comparison]=%3D&filters[city][value]=' . $this->apexCityId)->getContent();
        self::assertStringContainsString('Київ - Львів', $index);
        self::assertStringContainsString('Вечір', $index);
        $detail = (string) $this->http('GET', 'https://' . $this->adminHost . '/admin/service-lead/' . $lead->getId())->getContent();
        self::assertStringContainsString('Адреса: вул. Шевченка, 1', $detail);
        self::assertStringContainsString('Згода на обробку ПД', $detail);
    }

    public function testPricelistCalculatorRequiresConsent(): void
    {
        $em = $this->em();
        $row = (new ServicePrice())
            ->setItem($em->getReference(ServiceItem::class, $this->itemId))
            ->setCity($em->getReference(ServiceCity::class, $this->apexCityId))
            ->setNameUk('Миття вікон')->setPrice('500')->setUnitUk('м²')->setMaxQty(100)->setInCalculator(true)->setActive(true);
        $em->persist($row);
        $em->flush();
        $priceId = (int) $row->getId();
        $em->clear();

        $html = (string) $this->http('GET', 'https://' . $this->apex . '/calculator/')->getContent();
        self::assertStringContainsString('name="consent"', $html, 'згода у формі калькулятора за прайсом');
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', $html, $m));
        $base = ['_token' => html_entity_decode($m[1]), 'loc' => 'uk', 'qty' => [$priceId => '3']];

        $r = $this->post('/calculator/lead', $base + ['phone' => '+380670001184']);
        self::assertSame('/calculator/', $r->headers->get('Location'), 'без згоди — назад на калькулятор');
        self::assertNull($this->lead('+380670001184'));

        $r = $this->post('/calculator/lead', $base + ['phone' => '+380670001185', 'consent' => '1']);
        self::assertSame('/thank-you/?src=calc', $r->headers->get('Location'));
        $lead = $this->lead('+380670001185');
        self::assertNotNull($lead?->getConsentAt());
        self::assertStringContainsString('Миття вікон × 3', (string) $lead->getMessage());
    }

    public function testAreaCalculatorKeepsLeadFieldsAndExtraFields(): void
    {
        $em = $this->em();
        $type = (new ServiceCalcType())->setSite($em->getReference(ServiceSite::class, $this->siteId))->setNameUk('Генеральне')->setPricePerSqm('50')->setMinPrice('1000')->setActive(true);
        $em->persist($type);
        $em->flush();
        $typeId = (int) $type->getId();
        $em->clear();

        $html = (string) $this->http('GET', 'https://' . $this->apex . '/calculator-cleaning/')->getContent();
        self::assertStringContainsString('name="details[route]"', $html);
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', $html, $m));

        $r = $this->post('/calculator-cleaning/lead', [
            '_token' => html_entity_decode($m[1]), 'loc' => 'uk', 'type' => (string) $typeId, 'area' => '40', 'consent' => '1',
            'phone' => '+380670001186', 'details' => ['route' => 'Київ - Варшава', 'time' => 'Ранок'], 'address' => 'вул. Франка, 2',
        ]);
        self::assertStringContainsString('src=calc', (string) $r->headers->get('Location'));
        $lead = $this->lead('+380670001186');
        self::assertNotNull($lead);
        self::assertEquals(['route' => 'Київ - Варшава', 'time' => 'Ранок'], $lead->getDetails());
        self::assertSame(['address' => 'вул. Франка, 2'], $lead->getExtra(), 'довільні поля паку — і з калькулятора');
        self::assertStringContainsString('Генеральне', (string) $lead->getMessage());
    }

    /** Рев'ю PR #115: з полями заявки й згодою в калькуляторі за площею галочка згоди одна (її вже малює _lead_fields) */
    public function testAreaCalculatorRendersConsentOnce(): void
    {
        $em = $this->em();
        $em->persist((new ServiceCalcType())->setSite($em->getReference(ServiceSite::class, $this->siteId))->setNameUk('Генеральне')->setPricePerSqm('50')->setMinPrice('1000')->setActive(true));
        $em->flush();
        $em->clear();

        $html = (string) $this->http('GET', 'https://' . $this->apex . '/calculator-cleaning/')->getContent();
        self::assertSame(1, preg_match('~<form id="calc-form".*?</form>~s', $html, $m));
        self::assertStringContainsString('name="details[route]"', $m[0]);
        self::assertSame(1, substr_count($m[0], 'name="consent"'), 'одна галочка згоди у формі калькулятора');
    }

    /** Рев'ю PR #115: міні-калькулятор бере межі площі з app.calculator.area (тут 30–200), як і сервер, — не 10–5000 */
    public function testMiniCalculatorUsesConfiguredAreaBounds(): void
    {
        $mini = $this->calcMini();
        self::assertStringContainsString('<div class="calc-mini-field">', $mini, 'крок площі є');
        self::assertStringContainsString('id="calc-mini-range" min="30" max="200" step="5" value="50"', $mini);
        self::assertStringContainsString('id="calc-mini-area" value="50" min="30" max="200"', $mini);
        self::assertStringContainsString('|| 0, 30), 200)', $mini, 'оцінка обрізається тими самими межами');
    }

    /** @param array<string, mixed> $params */
    private function post(string $path, array $params): Response
    {
        return $this->http('POST', 'https://' . $this->apex . $path, $params, [
            'REMOTE_ADDR' => '10.13.' . random_int(0, 255) . '.' . random_int(1, 254),
            'HTTP_REFERER' => 'https://' . $this->apex . '/contacts/',
        ]);
    }

    private function lead(string $phone): ?ServiceLead
    {
        $this->em()->clear();

        return $this->em()->getRepository(ServiceLead::class)->findOneBy(['city' => $this->apexCityId, 'phone' => $phone]);
    }
}

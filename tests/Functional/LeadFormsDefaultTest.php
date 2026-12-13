<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceCalcType;
use App\Entity\ServiceLead;
use App\Entity\ServiceSite;
use App\Tests\Support\CalcMiniPage;

/**
 * Пак без app.lead_fields, app.lead_consent, app.lead_spam і app.calculator.area — форми й заявки як до #3/#40/#41:
 * у розмітці нема мітки часу _ft, полів заявки, згоди, Turnstile і їхніх стилів; пастка website мовчки веде назад на форму
 * без запису; короткий номер — «Перевірте номер телефону» без запису; ім'я з розміткою — звичайна заявка (не спам).
 */
final class LeadFormsDefaultTest extends SeoTestCase
{
    use CalcMiniPage;

    public function testFormsMarkupWithoutNewPackParams(): void
    {
        $em = $this->em();
        $em->persist((new ServiceCalcType())->setSite($em->getReference(ServiceSite::class, $this->siteId))->setNameUk('Генеральне')->setPricePerSqm('50')->setMinPrice('1000')->setActive(true));
        $em->flush();
        $em->clear();

        foreach (['/', '/contacts/', '/calculator-cleaning/'] as $page) {
            $r = $this->http('GET', 'https://' . $this->apex . $page);
            self::assertSame(200, $r->getStatusCode(), $page);
            $html = (string) $r->getContent();
            self::assertMatchesRegularExpression('~<form[^>]*action="/(lead|calculator-cleaning/lead)"~', $html, $page . ': форма заявки є');
            self::assertStringNotContainsString('name="_ft"', $html, $page . ': без app.lead_spam мітки часу нема');
            self::assertStringNotContainsString('challenges.cloudflare.com', $html, $page . ': Turnstile нема');
            self::assertStringNotContainsString('lead-fields', $html, $page . ': ні полів заявки, ні їхніх стилів');
            self::assertStringNotContainsString('lead-consent', $html, $page . ': ні згоди, ні її стилів');
            self::assertStringNotContainsString('name="consent"', $html, $page);
        }
    }

    public function testMiniCalculatorAsBeforeWithoutAreaParams(): void
    {
        $mini = $this->calcMini();
        self::assertStringContainsString('id="calc-mini-range" min="20" max="300" step="5" value="50"', $mini);
        self::assertStringContainsString('id="calc-mini-area" value="50" min="10" max="5000"', $mini);
        self::assertStringContainsString('|| 0, 10), 5000)', $mini);
        self::assertStringContainsString("value + ' ' + areaOut", $mini);
        self::assertStringContainsString('<a class="calc-mini-full" href="/calculator-cleaning/"', $mini);
        self::assertStringContainsString('<button type="submit" class="btn">', $mini);
    }

    public function testLeadProtectionAsBeforeWithoutLeadSpam(): void
    {
        $html = (string) $this->http('GET', 'https://' . $this->apex . '/contacts/')->getContent();
        self::assertSame(1, preg_match('~<form[^>]*action="/lead"[^>]*>.*?name="_token" value="([^"]+)"~s', $html, $m));
        $token = html_entity_decode($m[1]);
        $back = 'https://' . $this->apex . '/contacts/';
        $post = fn (array $p) => $this->http('POST', 'https://' . $this->apex . '/lead', $p + ['_token' => $token], [
            'REMOTE_ADDR' => '10.11.' . random_int(0, 255) . '.' . random_int(1, 254), 'HTTP_REFERER' => $back,
        ]);
        $find = function (string $phone): ?ServiceLead {
            $this->em()->clear();

            return $this->em()->getRepository(ServiceLead::class)->findOneBy(['city' => $this->apexCityId, 'phone' => $phone]);
        };

        // пастка: назад на форму, без запису (і без «спаму» в БД)
        $r = $post(['phone' => '+380670001161', 'website' => 'http://spam.example']);
        self::assertSame(302, $r->getStatusCode());
        self::assertSame('/contacts/', $r->headers->get('Location'));
        self::assertNull($find('+380670001161'));

        // короткий номер — назад з помилкою, без запису
        $r = $post(['phone' => '12345']);
        self::assertSame('/contacts/', $r->headers->get('Location'));
        self::assertNull($find('12345'));

        // латинський текст із посиланнями й розмітка в імені — звичайна заявка з конверсією (правил спаму нема)
        $r = $post(['phone' => '+380670001162', 'name' => '<b>Bob</b>', 'message' => 'Please call me back about https://example.com and www.example.org today']);
        self::assertStringContainsString('thank-you', (string) $r->headers->get('Location'));
        self::assertStringContainsString('src=form', (string) $r->headers->get('Location'));
        $lead = $find('+380670001162');
        self::assertNotNull($lead);
        self::assertNull($lead->getSpamReason());
        self::assertNull($lead->getConsentAt());
        self::assertNull($lead->getDetails());

        // адмінка без захисту форм: ні колонки «Спам», ні фільтра за нею
        $this->login($this->adminHost, $this->moderatorEmail, $this->password);
        $index = (string) $this->http('GET', 'https://' . $this->adminHost . '/admin/service-lead')->getContent();
        self::assertStringContainsString('+380670001162', $index, 'заявка в списку');
        self::assertStringNotContainsString('spamReason', $index);
    }

    public function testCalculatorHoneypotAsBeforeWithoutLeadSpam(): void
    {
        $em = $this->em();
        $type = (new ServiceCalcType())->setSite($em->getReference(ServiceSite::class, $this->siteId))->setNameUk('Генеральне')->setPricePerSqm('50')->setMinPrice('1000')->setActive(true);
        $em->persist($type);
        $em->flush();
        $typeId = (int) $type->getId();
        $em->clear();

        $html = (string) $this->http('GET', 'https://' . $this->apex . '/calculator-cleaning/')->getContent();
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', $html, $m));
        $post = fn (array $p) => $this->http('POST', 'https://' . $this->apex . '/calculator-cleaning/lead', $p + [
            '_token' => html_entity_decode($m[1]), 'loc' => 'uk', 'type' => (string) $typeId, 'area' => '50',
        ], ['REMOTE_ADDR' => '10.12.' . random_int(0, 255) . '.' . random_int(1, 254)]);

        $r = $post(['phone' => '+380670001171', 'website' => 'x']);
        self::assertSame('/calculator-cleaning/', $r->headers->get('Location'), 'пастка — назад на калькулятор');
        $r = $post(['phone' => '+380670001172', 'name' => '<b>Bob</b>']);
        self::assertStringContainsString('src=calc', (string) $r->headers->get('Location'));

        $this->em()->clear();
        $repo = $this->em()->getRepository(ServiceLead::class);
        self::assertNull($repo->findOneBy(['city' => $this->apexCityId, 'phone' => '+380670001171']));
        self::assertNull($repo->findOneBy(['city' => $this->apexCityId, 'phone' => '+380670001172'])?->getSpamReason());
        self::assertNotNull($repo->findOneBy(['city' => $this->apexCityId, 'phone' => '+380670001172']));
    }
}

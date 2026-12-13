<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceLead;
use App\Repository\ServiceCityRepository;
use App\ServiceSite\ApexCityPaths;
use App\ServiceSite\SiteLocales;
use Symfony\Component\Mime\Email;

final class ApexCityPathTest extends SeoTestCase
{
    private function enablePath(bool $active = true): void
    {
        $city = $this->city($this->branchCityId);
        $city->setApexPath('filial')->setActive($active)->setNoindex(true)->setLeadEmails('sales@example.test');
        $this->em()->flush();
        $this->em()->clear();
    }

    public function testRedirectsAndRobots(): void
    {
        $this->enablePath();
        $response = $this->http('GET', 'https://' . $this->branch . '/');
        self::assertSame(301, $response->getStatusCode());
        self::assertSame('https://' . $this->apex . '/filial/', $response->headers->get('Location'));
        $response = $this->http('GET', 'https://' . $this->branch . '/ru/anything/?a=1');
        self::assertSame(301, $response->getStatusCode());
        self::assertSame('https://' . $this->apex . '/ru/filial/?a=1', $response->headers->get('Location'), 'query (UTM) переноситься');
        $response = $this->http('GET', 'https://' . $this->branch . '/robots.txt');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Allow: /', (string) $response->getContent());
        self::assertStringNotContainsString('Disallow: /', (string) $response->getContent());
    }

    public function testWithoutPathKeepsHost(): void
    {
        $response = $this->http('GET', 'https://' . $this->branch . '/');
        self::assertNotSame(301, $response->getStatusCode());
    }

    public function testLeadAndMailUsePathCity(): void
    {
        $this->enablePath();
        $this->postLead('/filial/');
        $lead = $this->lastLead();
        self::assertSame($this->branchCityId, $lead->getCity()->getId());
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertStringContainsString($this->apex, $mail->getSubject());
        self::assertStringContainsString('Філія', $mail->getSubject());
    }

    public function testThanksDataLayerHasLeadCity(): void
    {
        $this->enablePath();
        $this->postLead('/filial/');
        $thanks = (string) $this->http('GET', 'https://' . $this->apex . '/thank-you/?src=form')->getContent();
        self::assertStringContainsString('city: ' . json_encode('Філія'), $thanks, 'generate_lead з розділу — місто заявки');
        $again = (string) $this->http('GET', 'https://' . $this->apex . '/thank-you/?src=form')->getContent();
        self::assertStringNotContainsString('city: ' . json_encode('Філія'), $again, 'флеш одноразовий');

        $this->postLead('/contacts/');
        $thanks = (string) $this->http('GET', 'https://' . $this->apex . '/thank-you/?src=form')->getContent();
        self::assertStringContainsString('city: ' . json_encode('Головне'), $thanks, 'звичайна сторінка — місто хоста');
    }

    public function testOtherPathUsesApex(): void
    {
        $this->enablePath();
        $this->postLead('/contacts/');
        self::assertSame($this->apexCityId, $this->lastLead()->getCity()->getId());
    }

    public function testInactivePathUsesApex(): void
    {
        $this->enablePath(false);
        $this->postLead('/filial/');
        self::assertSame($this->apexCityId, $this->lastLead()->getCity()->getId());
    }

    public function testLeadWithoutRefererUsesPostedCityPath(): void
    {
        $this->enablePath();
        $this->postLead(null, ['city_path' => '/filial/']);
        self::assertSame($this->branchCityId, $this->lastLead()->getCity()->getId());
        $this->postLead(null, ['city_path' => 'https://evil.example/filial/']);
        self::assertSame($this->apexCityId, $this->lastLead()->getCity()->getId(), 'лише шлях, не адреса');
    }

    public function testSwitcherUsesApexUrl(): void
    {
        $this->enablePath();
        $html = (string) $this->http('GET', 'https://' . $this->apex . '/')->getContent();
        self::assertStringContainsString('https://' . $this->apex . '/filial/', $html);
        self::assertStringNotContainsString('https://' . $this->branch . '/', $html);
    }

    public function testCityForPath(): void
    {
        $this->enablePath();
        $paths = new ApexCityPaths(static::getContainer()->get(ServiceCityRepository::class), static::getContainer()->get(SiteLocales::class));
        foreach (['/filial/', '/filial/x/', '/ru/filial/'] as $path) {
            self::assertSame($this->branchCityId, $paths->cityForPath($this->site(), $path)?->getId());
        }
        foreach (['/', '/other/'] as $path) {
            self::assertNull($paths->cityForPath($this->site(), $path));
        }
    }

    /** @param array<string, string> $extra */
    private function postLead(?string $path, array $extra = []): void
    {
        $page = (string) $this->http('GET', 'https://' . $this->apex . '/contacts/')->getContent();
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', $page, $matches));
        $response = $this->http('POST', 'https://' . $this->apex . '/lead', [
            '_token' => html_entity_decode($matches[1]),
            'phone' => '+38067' . random_int(1000000, 9999999),
        ] + $extra, ['REMOTE_ADDR' => '10.' . random_int(1, 250) . '.1.1'] + ($path !== null ? ['HTTP_REFERER' => 'https://' . $this->apex . $path] : []));
        self::assertStringStartsWith('/thank-you/', (string) $response->headers->get('Location'));
    }

    private function lastLead(): ServiceLead
    {
        $this->em()->clear();
        $lead = $this->em()->getRepository(ServiceLead::class)->findOneBy([], ['id' => 'DESC']);
        self::assertInstanceOf(ServiceLead::class, $lead);
        return $lead;
    }
}

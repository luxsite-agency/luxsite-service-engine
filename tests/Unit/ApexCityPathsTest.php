<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\ServiceCity;
use App\Entity\ServiceSite;
use App\EventSubscriber\ServiceHostSubscriber;
use App\Repository\ServiceCityRepository;
use App\Repository\ServiceSiteRepository;
use App\ServiceSite\ApexCityPaths;
use App\ServiceSite\ServiceHostResolver;
use App\ServiceSite\SiteLocales;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ApexCityPathsTest extends TestCase
{
    public function testCityForPath(): void
    {
        $site = new ServiceSite();
        $city = (new ServiceCity())->setApexPath('filial');
        $repository = $this->createMock(ServiceCityRepository::class);
        $repository->method('findActiveOnApexPath')->willReturnCallback(
            static fn (ServiceSite $s, string $segment): ?ServiceCity => $s === $site && $segment === 'filial' ? $city : null,
        );
        $paths = new ApexCityPaths($repository);
        foreach (['/filial/', '/filial/x/', '/filial/ru/'] as $path) {
            self::assertSame($city, $paths->cityForPath($site, $path));
        }
        foreach (['/', '/other/', '/ru/filial/'] as $path) {
            self::assertNull($paths->cityForPath($site, $path));
        }
    }

    public function testMountKeepsRequestPayloadAndAssetBasePath(): void
    {
        $site = (new ServiceSite())->setApexDomain('site.example');
        $apex = (new ServiceCity())->setSite($site)->setIsApex(true)->setHost('site.example');
        $branch = (new ServiceCity())->setSite($site)->setApexPath('filial')->setHost('branch.site.example');
        $cities = $this->createStub(ServiceCityRepository::class);
        $cities->method('findActiveByHost')->willReturn($apex);
        $cities->method('findActiveOnApexPath')->willReturn($branch);
        $subscriber = new ServiceHostSubscriber(
            new ServiceHostResolver($this->createStub(ServiceSiteRepository::class), $cities),
            new SiteLocales(new RequestStack(), ['uk', 'ru']),
            new ApexCityPaths($cities),
            'admin.example',
        );
        $request = Request::create('https://site.example/filial/ru/services/a/?utm_source=x', 'POST', ['name' => 'Тест']);
        $request->headers->set('Referer', 'https://site.example/filial/ru/');
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        $subscriber->onKernelRequest($event);

        self::assertFalse($event->hasResponse());
        self::assertSame($branch, $request->attributes->get(ServiceHostSubscriber::ATTR_CITY));
        self::assertSame('/filial', $request->attributes->get(ServiceHostSubscriber::ATTR_CITY_FOLDER));
        self::assertSame('/filial', $request->getBaseUrl());
        self::assertSame('', $request->getBasePath());
        self::assertSame('/ru/services/a/', $request->getPathInfo());
        self::assertSame('https://site.example/filial/ru/services/a/?utm_source=x', $request->getUri());
        self::assertSame('POST', $request->getMethod());
        self::assertSame('Тест', $request->request->get('name'));
        self::assertSame('https://site.example/filial/ru/', $request->headers->get('Referer'));
    }

    public function testIndexPolicyAndPublicPageLinks(): void
    {
        $site = (new ServiceSite())->setApexDomain('site.example');
        $branch = (new ServiceCity())->setSite($site)->setHost('branch.site.example')->setApexPath('filial');
        self::assertTrue($branch->isApexPathIndexable('/'));
        self::assertFalse($branch->isApexPathIndexable('/contacts/'));
        $branch->setApexIndexPaths("/\r\n/contacts/\r\n");
        self::assertTrue($branch->isApexPathIndexable('/contacts/'));
        self::assertFalse($branch->isApexPathIndexable('/faq/'));
        $branch->setApexIndexPaths('*');
        self::assertTrue($branch->isApexPathIndexable('/faq/'));

        foreach (['/ru/contacts/?a=1', '/filial/ru/contacts/?a=1', '/ru/filial/contacts/?a=1'] as $path) {
            self::assertSame('https://site.example/filial/ru/contacts/?a=1', $branch->publicPageUrl($path));
        }
    }
}

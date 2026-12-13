<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\ServiceCity;
use App\Entity\ServiceSite;
use App\Repository\ServiceCityRepository;
use App\ServiceSite\ApexCityPaths;
use App\ServiceSite\SiteLocales;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;

final class ApexCityPathsTest extends TestCase
{
    public function testCityForPath(): void
    {
        $site = new ServiceSite();
        $city = new ServiceCity();
        $repository = $this->createMock(ServiceCityRepository::class);
        $repository->method('findActiveOnApexPath')->willReturnCallback(
            static fn (ServiceSite $s, string $segment): ?ServiceCity => $s === $site && $segment === 'filial' ? $city : null,
        );
        $paths = new ApexCityPaths($repository, new SiteLocales(new RequestStack(), ['uk', 'ru']));
        foreach (['/filial/', '/filial/x/', '/ru/filial/'] as $path) {
            self::assertSame($city, $paths->cityForPath($site, $path));
        }
        foreach (['/', '/other/'] as $path) {
            self::assertNull($paths->cityForPath($site, $path));
        }
    }
}

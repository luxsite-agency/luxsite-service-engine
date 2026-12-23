<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Tests\Support\DistrictsPrefixKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DistrictsPrefixValidationTest extends TestCase
{
    #[DataProvider('invalidPrefixes')]
    public function testKernelRejectsInvalidDistrictsPrefix(string $prefix, array $parameters = []): void
    {
        $kernel = new DistrictsPrefixKernel(['app.districts_prefix' => $prefix] + $parameters);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('app.districts_prefix');
        try {
            $kernel->boot();
            $kernel->getContainer()->get('router')->getRouteCollection();
        } finally {
            $kernel->shutdown();
        }
    }

    public static function invalidPrefixes(): iterable
    {
        yield ['Bad/Seg'];
        yield ["districts\n"];
        yield ['services'];
        yield ['news', ['app.blog_prefix' => 'news']];
        yield ['articles', ['app.blog_prefix' => 'articles']];
        yield ['en', ['app.locales' => ['en']]];
        yield ['updates', ['app.post_sections' => ['news' => ['prefix' => 'updates']]]];
        yield ['articles', ['app.post_sections' => ['articles' => []]]];
    }
}

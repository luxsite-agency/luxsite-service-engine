<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\ServiceSite\DistrictLive;
use App\ServiceSite\Relations;
use App\ServiceSite\SiteLocales;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;

final class DistrictLiveConfigTest extends TestCase
{
    #[DataProvider('badConfigs')]
    public function testRejectsInvalidConfig(array $config, string $message): void
    {
        $relations = new Relations([
            'case_districts' => ['from' => 'page', 'to' => 'district', 'reverse' => ['key' => 'district_cases']],
        ]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new DistrictLive($this->createStub(EntityManagerInterface::class), $relations, new SiteLocales(new RequestStack()), new RequestStack(), $config);
    }

    public static function badConfigs(): iterable
    {
        yield 'unknown relation lists direct and reverse keys' => [
            ['relation' => 'nope', 'min' => 1], 'case_districts, district_cases',
        ];
        yield 'invalid minimum' => [['relation' => 'district_cases', 'min' => 0], 'app.district_live.min'];
    }
}

<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

final class DistrictLiveKernel extends Kernel
{
    public static ?array $districtLive = null;

    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.locales', ['uk', 'ru', 'en']);
        $container->parameters()->set('app.relations', [
            'case_districts' => ['from' => 'page', 'to' => 'district', 'reverse' => ['key' => 'district_cases']],
            'district_items' => ['from' => 'district', 'to' => 'item'],
        ]);
        $container->parameters()->set('app.district_live', self::$districtLive);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/district-live-' . md5(serialize(self::$districtLive));
    }

    protected function getContainerClass(): string
    {
        return parent::getContainerClass() . '_' . md5(serialize(self::$districtLive));
    }
}

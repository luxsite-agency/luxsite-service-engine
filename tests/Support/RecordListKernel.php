<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** RelationsKernel з додатковим полем статті — фільтр record_list() за app.custom_fields */
final class RecordListKernel extends RelationsKernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.custom_fields', ['post' => [['key' => 'level', 'type' => 'string', 'label' => ['uk' => 'Рівень']]]]);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/record-list';
    }
}

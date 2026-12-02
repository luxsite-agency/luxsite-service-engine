<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Пак вмикає облік джерел (app.source_stats) з часовим поясом сайту */
final class SourceStatsKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.source_stats', ['timezone' => 'America/New_York', 'days' => 400]);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/source-stats';
    }
}

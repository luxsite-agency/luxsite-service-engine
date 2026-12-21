<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Ядро з англійською (app.locales як у паку сателітів США): в адмінці міста є вкладка English. Окремий кеш. */
final class EnLocaleKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.locales', ['en', 'uk', 'ru']);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/enlocale';
    }
}

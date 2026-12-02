<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Сайт з HSTS з паку (app.hsts) */
final class HstsKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.hsts', 'max-age=31536000; includeSubDomains');
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/hsts';
    }
}

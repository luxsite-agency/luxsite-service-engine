<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** app.fixed_pages: розділ /services/ вимкнено (404), /districts/ — 301 на адресу, блог і сторінку подяки вимкнено */
final class SectionsOffKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.fixed_pages', ['services' => false, 'districts' => '/areas/', 'blog' => false, 'thanks' => false]);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/sections-off';
    }
}

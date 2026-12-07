<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Англомовний довідник на сторінках app.pages: адреси до трьох сегментів, /x/index.html → /x/ */
final class PageDepthKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.locales', ['en']);
        $container->parameters()->set('app.pages', true);
        $container->parameters()->set('app.clean_urls', ['index_html' => true]);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/page-depth';
    }
}

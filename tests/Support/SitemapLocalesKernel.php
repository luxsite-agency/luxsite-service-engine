<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** uk + ru + en зі сторінками app.pages і окремою картою на кожну мову (app.sitemap_split_locales) */
final class SitemapLocalesKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.locales', ['uk', 'ru', 'en']);
        $container->parameters()->set('app.catalog.url_scheme', 'slug');
        $container->parameters()->set('app.pages', true);
        $container->parameters()->set('app.sitemap_split_locales', true);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/sitemap-locales';
    }
}

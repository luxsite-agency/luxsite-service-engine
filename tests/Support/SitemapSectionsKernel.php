<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Довідник на сторінках app.pages з картами розділів (app.sitemap_sections) */
final class SitemapSectionsKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.locales', ['en']);
        $container->parameters()->set('app.pages', true);
        $container->parameters()->set('app.sitemap_sections', [
            'knowledge' => [],
            'goods' => ['under' => ['goods']],
            'images' => ['image' => 'img', 'caption' => 'img_caption'],
        ]);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/sitemap-sections';
    }
}

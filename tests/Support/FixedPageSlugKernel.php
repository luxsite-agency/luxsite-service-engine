<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Сайт, де /faq/ і /about/ — звичайні сторінки app.pages: фіксовані розділи вимкнено (app.fixed_pages: false) */
final class FixedPageSlugKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.pages', true);
        $container->parameters()->set('app.fixed_pages', ['faq' => false, 'about' => false, 'reviews' => true]);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/fixed-page-slug';
    }
}

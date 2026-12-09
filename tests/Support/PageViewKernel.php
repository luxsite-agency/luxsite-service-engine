<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Сайт [en, ru] зі сторінкою на своєму шаблоні з паку: templates/services/page/view/<ключ>.html.twig (фікстура — tests/Fixtures/view-pack) */
final class PageViewKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.locales', ['en', 'ru']);
        $container->parameters()->set('app.catalog.url_scheme', 'slug');
        $container->parameters()->set('app.pages', true);
        $container->extension('twig', ['paths' => [\dirname(__DIR__) . '/Fixtures/view-pack/templates' => null]]);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/page-view';
    }
}

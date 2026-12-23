<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Сайт [en, ru] з публічними сторінками кейсів (/case/) і команди (/member/): app.entity_pages */
final class EntityPagesKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.locales', ['en', 'ru']);
        $container->parameters()->set('app.catalog.url_scheme', 'slug');
        $container->parameters()->set('app.entity_pages', ['work' => 'case', 'member' => 'member']);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/entity-pages';
    }
}

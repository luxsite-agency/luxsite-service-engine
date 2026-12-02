<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Розгортання en + es + ru: en без префікса, /es/ і /ru/; сторінки app.pages від кореня (схема slug), коди мов як у паку */
final class EnEsRuKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.locales', ['en', 'es', 'ru']);
        $container->parameters()->set('app.locale_codes', [
            'en' => ['hreflang' => 'en', 'og' => 'en_US', 'schema' => 'en-US', 'label' => 'EN'],
            'es' => ['hreflang' => 'es', 'og' => 'es_US', 'schema' => 'es-US', 'label' => 'ES'],
            'ru' => ['hreflang' => 'ru', 'og' => 'ru_RU', 'schema' => 'ru', 'label' => 'RU'],
        ]);
        $container->parameters()->set('app.catalog.url_scheme', 'slug');
        $container->parameters()->set('app.pages', true);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/en-es-ru';
    }
}

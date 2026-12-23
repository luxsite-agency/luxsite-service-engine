<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

final class DistrictsPrefixKernel extends Kernel
{
    /** @param array<string, mixed> $parameters */
    public function __construct(private readonly array $parameters = [])
    {
        parent::__construct('test', true);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        foreach ($this->parameters + ['app.districts_prefix' => 'service-areas', 'app.catalog.url_scheme' => 'root'] as $name => $value) {
            $container->parameters()->set($name, $value);
        }
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/districts-prefix-' . hash('sha256', serialize($this->parameters));
    }

    protected function getContainerClass(): string
    {
        return parent::getContainerClass() . '_' . hash('sha256', serialize($this->parameters));
    }
}

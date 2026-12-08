<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Пак із власним services/robots.txt.twig (tests/Fixtures/robots-pack) */
final class RobotsTemplateKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->extension('twig', ['paths' => [\dirname(__DIR__) . '/Fixtures/robots-pack/templates' => null]]);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/robots-template';
    }
}

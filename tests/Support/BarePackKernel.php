<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Пак (tests/Fixtures/bare-pack) перекриває порожніми блоки engine_head_scripts, engine_body_scripts і lead_widget */
final class BarePackKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->extension('twig', ['paths' => [\dirname(__DIR__) . '/Fixtures/bare-pack/templates' => null]]);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/bare-pack';
    }
}

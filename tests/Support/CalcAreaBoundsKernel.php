<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Калькулятор за площею з власними межами площі (app.calculator.area: min 30, max 200).
 */
final class CalcAreaBoundsKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $p = $container->parameters();
        $p->set('app.calculator.area', ['quote' => true, 'quantity' => true, 'min' => 30, 'max' => 200]);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/calc-area-bounds';
    }
}

<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Калькулятор за площею з сумою, без кроку площі й з обов'язковими полями заявки (app.calculator.area) і згодою.
 */
final class CalcAreaLeadFieldsKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $p = $container->parameters();
        $p->set('app.calculator.area', ['quote' => true, 'quantity' => false, 'lead_fields' => true]);
        $p->set('app.lead_fields', [['key' => 'route', 'label' => 'Маршрут', 'required' => true]]);
        $p->set('app.lead_consent', ['enabled' => true, 'text' => [], 'policy_text' => [], 'policy_url' => []]);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/calc-area-fields';
    }
}

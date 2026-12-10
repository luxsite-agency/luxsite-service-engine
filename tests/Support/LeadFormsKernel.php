<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Ядро з усіма можливостями форм заявки разом: поля заявки (app.lead_fields: маршрут — required, час — select зі списку,
 * дата), довільні поля (app.lead.extra_fields: адреса), згода (app.lead_consent) і поля заявки в калькуляторі за площею
 * (app.calculator.area.lead_fields). Окремий кеш, щоб не перетиратися з основним тестовим контейнером.
 */
final class LeadFormsKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $p = $container->parameters();
        $p->set('app.lead_fields', [
            ['key' => 'route', 'label' => ['uk' => 'Маршрут', 'ru' => 'Маршрут'], 'type' => 'text', 'required' => true],
            ['key' => 'time', 'label' => ['uk' => 'Час', 'ru' => 'Время'], 'type' => 'select', 'source' => 'list',
                'options' => ['Ранок', ['value' => 'evening', 'label' => ['uk' => 'Вечір', 'ru' => 'Вечер']]]],
            ['key' => 'date', 'label' => ['uk' => 'Дата', 'ru' => 'Дата'], 'type' => 'date', 'min_days' => 0, 'max_days' => 60],
        ]);
        $p->set('app.lead.extra_fields', [['key' => 'address', 'label' => 'Адреса']]);
        $p->set('app.lead_consent', ['enabled' => true, 'text' => [], 'policy_text' => [], 'policy_url' => []]);
        $p->set('app.calculator.area', ['quote' => true, 'quantity' => true, 'min' => 10, 'max' => 5000, 'lead_fields' => true]);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/leadforms';
    }
}

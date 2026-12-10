<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Приймач /__lead і /__visit (app.site_receiver) у паку, де ввімкнено й захист форм (app.lead_spam), і згоду
 * (app.lead_consent), і поля заявки (app.lead_fields): ці правила діють на форми рушія, а не на приймач.
 */
final class SiteReceiverLeadFormsKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $p = $container->parameters();
        $p->set('app.site_receiver', ['default_next' => '/consultation/?sent=1']);
        $p->set('app.lead_spam', ['phone_country_codes' => ['380', '0'], 'min_seconds' => 3]);
        $p->set('app.lead_consent', ['enabled' => true, 'text' => [], 'policy_text' => [], 'policy_url' => []]);
        $p->set('app.lead_fields', [['key' => 'route', 'label' => 'Маршрут', 'required' => true]]);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/site-receiver-leadforms';
    }
}

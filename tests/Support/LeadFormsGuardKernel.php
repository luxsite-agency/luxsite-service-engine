<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Усе разом (одне ядро на кілька тестів — кожен клас ядра тримає свій контейнер у пам'яті процесу PHPUnit): захист форм
 * (app.lead_spam, як у LeadSpamKernel), згода (app.lead_consent), приймач /__lead, обов'язкове поле заявки (app.lead_fields)
 * і калькулятор за площею з сумою, без кроку площі, з полями заявки (app.calculator.area); CRM — RecordingCrm.
 * Форма /lead без details (коротка, #42) полів заявки не вимагає.
 */
final class LeadFormsGuardKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $p = $container->parameters();
        $p->set('app.lead_spam', LeadSpamKernel::SPAM);
        $p->set('app.site_receiver', ['default_next' => '/consultation/?sent=1', 'telegram' => false]);
        $p->set('app.lead_consent', ['enabled' => true, 'text' => [], 'policy_text' => [], 'policy_url' => []]);
        $p->set('app.lead_fields', [['key' => 'route', 'label' => 'Маршрут', 'required' => true]]);
        $p->set('app.calculator.area', ['quote' => true, 'quantity' => false, 'lead_fields' => true]);
        $p->set('app.crm', ['system' => RecordingCrm::SYSTEM]);
        $container->services()->set(RecordingCrm::class)->autowire()->autoconfigure()->tag('app.lead_crm');
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/leadforms-guard';
    }
}

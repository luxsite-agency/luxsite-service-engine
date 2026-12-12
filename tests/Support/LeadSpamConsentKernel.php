<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Захист форм (app.lead_spam, як у LeadSpamKernel) разом зі згодою (app.lead_consent) і приймачем /__lead; CRM — RecordingCrm.
 */
final class LeadSpamConsentKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $p = $container->parameters();
        $p->set('app.lead_spam', LeadSpamKernel::SPAM);
        $p->set('app.site_receiver', ['default_next' => '/consultation/?sent=1', 'telegram' => false]);
        $p->set('app.lead_consent', ['enabled' => true, 'text' => [], 'policy_text' => [], 'policy_url' => []]);
        $p->set('app.crm', ['system' => RecordingCrm::SYSTEM]);
        $container->services()->set(RecordingCrm::class)->autowire()->autoconfigure()->tag('app.lead_crm');
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/leadspam-consent';
    }
}

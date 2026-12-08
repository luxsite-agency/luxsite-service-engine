<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\MockHttpClient;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/** Приймач /__lead разом із CRM сайту telegram (app.crm): обидва шлють у той самий фейк Telegram */
final class SiteReceiverCrmKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.site_receiver', ['default_next' => '/'])->set('app.crm', ['system' => 'telegram']);
        $container->services()->set('app.crm_http_client', MockHttpClient::class)->args([service(TelegramFake::class)]);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/site-receiver-crm';
    }
}

<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Приймач /__lead з окремими вимикачами каналів: без запису в БД (лише Telegram) */
final class SiteReceiverNoStoreKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.site_receiver', ['default_next' => '/consultation/?sent=1', 'store' => false]);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/site-receiver-nostore';
    }
}

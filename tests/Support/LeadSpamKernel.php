<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Ядро з увімкненим захистом форм (app.lead_spam) так, як його вмикає пак сателітів: мітка часу обов'язкова, стоп-слова.
 * Окремий кеш, щоб не перетиратися з основним тестовим контейнером.
 */
final class LeadSpamKernel extends Kernel
{
    public const array SPAM = ['time_required' => true, 'block_words' => ['contact form']];

    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.lead_spam', self::SPAM);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/leadspam';
    }
}

<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Сайт на сторінках app.pages із зв'язками між записами (app.relations): стаття ↔ послуги, автор-сторінка, кейс → послуги */
class RelationsKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.pages', true);
        $container->parameters()->set('app.locales', ['uk', 'ru', 'en', 'es']);
        $container->parameters()->set('app.relations', [
            'post_items' => [
                'from' => 'post', 'to' => 'item', 'multiple' => true, 'ordered' => true, 'primary' => true,
                'label' => ['uk' => 'Послуги статті'],
                'reverse' => ['key' => 'item_posts', 'label' => ['uk' => 'Статті послуги']],
            ],
            'author' => [
                'from' => 'post', 'to' => 'page', 'to_parent' => 'team', 'multiple' => false,
                'label' => ['uk' => 'Автор'],
                'reverse' => ['key' => 'author_posts', 'label' => ['uk' => 'Публікації автора']],
            ],
            'post_authors' => [
                'from' => 'post', 'to' => 'page', 'to_parent' => 'team', 'ordered' => true, 'primary' => true,
                'label' => ['uk' => 'Автори статті'],
                'reverse' => ['key' => 'author_articles', 'label' => ['uk' => 'Статті автора'], 'editable' => true],
            ],
            'see_also' => ['from' => 'post', 'to' => 'post', 'multiple' => true, 'label' => ['uk' => 'Дивіться також']],
            'case_districts' => [
                'from' => 'page', 'from_parent' => 'cases', 'to' => 'district', 'ordered' => true,
                'reverse' => ['key' => 'district_cases'],
            ],
            'case_main_districts' => ['from' => 'page', 'from_parent' => 'cases', 'to' => 'district', 'to_city' => ['main']],
            'post_districts' => ['from' => 'post', 'to' => 'district'],
            'district_items' => ['from' => 'district', 'to' => 'item'],
            'case_items' => [
                'from' => 'page', 'from_parent' => 'cases', 'to' => 'item', 'to_category' => ['svc'], 'multiple' => true,
                'label' => ['uk' => 'Послуги кейсу'],
            ],
        ]);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/relations';
    }
}

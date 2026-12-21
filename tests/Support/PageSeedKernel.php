<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Англомовний сайт-каталог на сторінках app.pages: поля запису з паку (app.custom_fields.page), обкладинка й галерея з seed */
final class PageSeedKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.locales', ['en']);
        $container->parameters()->set('app.pages', true);
        $container->parameters()->set('app.custom_fields', ['page' => [
            ['key' => 'price', 'label' => ['uk' => 'Ціна', 'en' => 'Price'], 'filter' => true],
            ['key' => 'village', 'label' => ['uk' => 'Селище', 'en' => 'Village']],
            ['key' => 'note', 'label' => ['uk' => 'Примітка', 'en' => 'Note'], 'localized' => true],
            ['key' => 'faq', 'type' => 'list', 'label' => ['uk' => 'FAQ', 'en' => 'FAQ'], 'fields' => [
                ['key' => 'question', 'type' => 'text', 'localized' => true],
                ['key' => 'answer', 'type' => 'html', 'localized' => true],
                ['key' => 'links', 'type' => 'list', 'fields' => [['key' => 'cta', 'type' => 'link']]],
            ]],
            ['key' => 'kind', 'type' => 'select', 'label' => ['uk' => 'Тип', 'en' => 'Kind'], 'options' => ['a' => 'A', 'b' => 'B']],
            ['key' => 'layout', 'type' => 'blocks', 'shared' => ['page' => 'shared-blocks'], 'types' => [
                ['key' => 'hero', 'label' => ['uk' => 'Герой', 'en' => 'Hero'], 'fields' => [
                    ['key' => 'title', 'type' => 'text', 'localized' => true],
                    ['key' => 'mode', 'type' => 'select', 'options' => ['image' => 'Image', 'text' => 'Text']],
                    ['key' => 'note', 'type' => 'text', 'show_if' => ['field' => 'mode', 'equals' => 'text']],
                ]],
            ]],
        ], 'item' => [
            ['key' => 'tonnage', 'label' => ['uk' => 'Тоннаж', 'en' => 'Tonnage']],
        ], 'category' => [
            ['key' => 'badge', 'label' => ['uk' => 'Бейдж', 'en' => 'Badge']],
        ]]);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/page-seed';
    }
}

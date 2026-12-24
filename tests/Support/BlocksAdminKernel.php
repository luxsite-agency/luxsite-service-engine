<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Рушій зі сторінками app.pages і полем blocks (глобальні блоки на службовій сторінці shared-blocks): форма адмінки */
final class BlocksAdminKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.pages', true);
        $container->parameters()->set('app.custom_fields', ['page' => [
            ['key' => 'tagline', 'type' => 'text', 'localized' => true, 'label' => ['uk' => 'Слоган']],
            ['key' => 'body', 'type' => 'html', 'localized' => true, 'label' => ['uk' => 'Тіло']],
            ['key' => 'plain', 'type' => 'textarea', 'label' => ['uk' => 'Примітка']],
            ['key' => 'layout', 'type' => 'blocks', 'label' => ['uk' => 'Блоки'], 'shared' => ['page' => 'shared-blocks'], 'types' => [
                ['key' => 'certs', 'label' => ['uk' => 'Сертифікати'], 'fields' => [
                    ['key' => 'title', 'type' => 'text', 'localized' => true],
                    ['key' => 'intro', 'type' => 'html'],
                    ['key' => 'mode', 'type' => 'select', 'options' => ['a' => 'A', 'b' => 'B']],
                    ['key' => 'note', 'type' => 'text', 'show_if' => ['field' => 'mode', 'equals' => 'b']],
                ]],
                ['key' => 'team', 'label' => ['uk' => 'Команда'], 'fields' => [
                    ['key' => 'people', 'type' => 'records', 'of' => 'member', 'label' => ['uk' => 'Люди']],
                ]],
            ]],
        ], 'member' => [
            ['key' => 'quote', 'type' => 'text', 'localized' => true, 'label' => ['uk' => 'Цитата']],
            ['key' => 'layout', 'type' => 'blocks', 'label' => ['uk' => 'Блоки'], 'types' => [['key' => 'quote_block', 'fields' => [['key' => 'text', 'type' => 'text']]]]],
        ]]);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/blocks-admin';
    }
}

<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Два розділи статей (app.post_sections): news — типовий, blog; 10 статей на сторінку списку. */
final class PostSectionsKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $p = $container->parameters();
        $p->set('app.post_sections', ['news' => ['prefix' => 'news'], 'blog' => ['prefix' => 'blog']]);
        $p->set('app.post_section_default', 'news');
        $p->set('app.blog_per_page', 10);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/post-sections';
    }
}

<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Англомовний довідник [en, ru] з графом JSON-LD сторінок із паку (app.page_schema): вузли бренду, WebPage з датами, FAQ з тексту */
final class PageSchemaKernel extends Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.locales', ['en', 'ru']);
        $container->parameters()->set('app.catalog.url_scheme', 'slug');
        $container->parameters()->set('app.pages', true);
        $container->parameters()->set('app.page_schema', [
            'locales' => ['en'],
            'nodes' => [
                ['@context' => 'https://schema.org', '@type' => 'Organization', '@id' => '{base}/#org', 'name' => 'Guide Org', 'url' => '{base}/'],
                ['@context' => 'https://schema.org', '@type' => ['Attorney', 'LegalService'], '@id' => '{base}/#attorney', 'name' => 'Law Group P.C.', 'telephone' => '+15550000000'],
            ],
            'website' => ['@context' => 'https://schema.org', '@type' => 'WebSite', '@id' => '{base}/#website', 'name' => 'Guide Org', 'url' => '{base}/'],
            'webpage' => [
                'isPartOf' => ['@id' => '{base}/#website'],
                'author' => ['@type' => 'Person', 'name' => 'Jane Lawyer', 'url' => '{base}/attorney/'],
                'speakable' => ['@type' => 'SpeakableSpecification', 'cssSelector' => ['.lede', '.keyfacts']],
            ],
            'fields' => ['datePublished' => 'published', 'dateModified' => 'modified', 'lastReviewed' => 'reviewed', 'name' => 'ld_name', 'description' => 'ld_description'],
            'home' => ['name' => 'NY Guide: The Complete Guide | Guide Org | Brand', 'datePublished' => '2026-07-31', 'dateModified' => '2026-10-31'],
            'crumbs_after_home' => [['name' => ['en' => 'New York Guide', 'ru' => 'Справочник'], 'url' => '/']],
            'crumb_parent' => 'crumb_parent',
            'faq_locales' => ['en'],
            'pages' => ['benefit-calculator' => [['@context' => 'https://schema.org', '@type' => 'WebApplication', 'name' => 'Calculator', 'url' => '{base}/benefit-calculator/']]],
        ]);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '/page-schema';
    }
}

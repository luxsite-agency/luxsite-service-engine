<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace Acme\Reports;

use Acme\Reports\Controller\ReportsController;
use Acme\Reports\Twig\ReportsExtension;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/** Фікстура розширення: конфіг reports.title (з паку, config/extensions/reports.yaml), сервіс, контролер, функція Twig, міграції. */
final class ReportsBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()->children()->scalarNode('title')->defaultValue('Reports')->end()->end();
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        // міграції розширення рушій не знає: бандл сам додає свою теку
        $builder->prependExtensionConfig('doctrine_migrations', ['migrations_paths' => ['Acme\\Reports\\Migrations' => $this->getPath() . '/migrations']]);
    }

    /** @param array{title: string} $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $services->set(ReportCounter::class)->args([service('doctrine.dbal.default_connection'), $config['title']])->public();
        $services->set(ReportsExtension::class)->args([service(ReportCounter::class)])->tag('twig.extension');
        $services->set(ReportsController::class)->args([service(ReportCounter::class), service('twig')])->tag('controller.service_arguments')->public();
    }
}

<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

namespace App;

use App\Extension\SiteExtensions;
use App\ServiceSite\CalculatorRoutes;
use App\ServiceSite\CatalogUrls;
use App\ServiceSite\LocalizedRoutes;
use App\ServiceSite\PostSections;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\Config\Resource\FileExistenceResource;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Routing\RouteCollection;

class Kernel extends BaseKernel
{
    // дефолтні імпорти трейта під іншими іменами, щоб дописати до них пак (як у shop-engine)
    use MicroKernelTrait {
        configureContainer as private configureContainerDefaults;
        configureRoutes as private configureRoutesDefaults;
        loadRoutes as private loadRoutesDefaults;
        registerBundles as private registerBundlesDefaults;
    }

    /** false — ще не читали; null — файла розширень нема */
    private SiteExtensions|false|null $extensions = false;

    /**
     * PSR-4 розширень паку реєструється вже тут: веб-сервер не викликає boot() — перший запит іде handle() → preBoot(),
     * і список бандлів береться з кешу (…bundles.php) ще до будь-якого нашого коду. Без цього консоль працює, а кожен
     * веб-запит падає «Class …Bundle not found».
     */
    public function __construct(string $environment, bool $debug)
    {
        parent::__construct($environment, $debug);
        $this->extensions()?->registerAutoload();
    }

    /**
     * var/theme/templates — живі шаблони під токеном (ThemeService), перший шлях Twig; FilesystemLoader кидає виняток,
     * якщо теки нема, тож гарантуємо її (на сервері var/theme — симлінк на shared/theme, на стенді — mount).
     */
    public function boot(): void
    {
        $dir = $this->getProjectDir() . '/var/theme/templates';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        // PSR-4 розширень — до parent::boot(): список бандлів береться з кешу (…bundles.php) без registerBundles()
        $this->extensions()?->registerAutoload();
        parent::boot();
    }

    /** Файл розширень — ресурс контейнера: у debug зміна чи поява файла перебудовує кеш (і список бандлів) */
    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $file = $this->extensionsFile();
        $container->addResource(is_file($file) ? new FileResource($file) : new FileExistenceResource($file));
        // розділи статей (app.post_sections): вимога й типове значення параметра blog_section маршрутів статей
        // (%app.post_prefix_requirement%, %app.post_prefix_default% в атрибутах BlogController) — з параметрів паку
        $container->addCompilerPass(new class implements \Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $default = $container->getParameter('app.post_section_default');
                $sections = new PostSections((array) $container->getParameter('app.post_sections'), \is_string($default) ? $default : null, (string) $container->getParameter('app.blog_prefix'));
                $container->setParameter('app.post_prefix_requirement', $sections->requirement());
                $container->setParameter('app.post_prefix_default', $sections->defaultPrefix());
            }
        });
    }

    /**
     * Розширення паку (site.yaml → extensions): bin/site deploy кладе код у extensions/<ім'я>/ релізу й генерує цей файл.
     * protected — тестове ядро (tests/Support/ExtensionKernel) бере розширення з тимчасової теки.
     */
    protected function extensionsFile(): string
    {
        return $this->getProjectDir() . '/config/site/extensions.php';
    }

    private function extensions(): ?SiteExtensions
    {
        if ($this->extensions === false) {
            $this->extensions = SiteExtensions::load($this->extensionsFile(), $this->getProjectDir());
        }

        return $this->extensions;
    }

    /**
     * Бандли рушія (config/bundles.php) і, якщо є config/site/extensions.php, — бандли розширень паку (PSR-4 кожного
     * реєструється тут, до контейнера: composer рушія про них не знає). Файла нема — як без розширень.
     */
    public function registerBundles(): iterable
    {
        yield from $this->registerBundlesDefaults();
        yield from $this->extensions()?->bundles() ?? [];
    }

    /**
     * @return list<string> An array of allowed values for APP_ENV
     */
    private function getAllowedEnvs(): array
    {
        return ['prod', 'dev', 'test'];
    }

    /**
     * Параметри конкретного сайту (пак: тема, CRM (app.crm, app.pipedrive), редіректи зі старого сайту, схема URL каталогу…) —
     * у config/site/parameters.local.yaml поза git (деплой копіює туди config/parameters.yaml паку).
     * Імпорт після services.yaml, щоб перекрити його дефолти; у тестах не вантажиться.
     * Дзеркало config/store/parameters.local.yaml у shop-engine. protected — тестове ядро (tests/Support) підставляє параметри паку.
     */
    protected function configureContainer(ContainerConfigurator $container): void
    {
        $this->configureContainerDefaults($container);

        if ('test' !== $this->environment) {
            $container->import($this->getConfigDir().'/site/parameters.local.yaml', null, 'not_found');
        }
        // конфіг розширень із паку (config/extensions/<ім'я>.yaml → config/site/extensions/<ім'я>.yaml релізу)
        foreach ($this->extensions()?->names() ?? [] as $name) {
            $container->import(\dirname($this->extensionsFile()) . '/extensions/' . $name . '.yaml', null, 'not_found');
        }
    }

    /**
     * Маршрути каталогу залежать від паку: один сайт живе на /services/<категорія>/<послуга>/
     * (nested), інший — на /services/<послуга>/ (flat), третій (з Joomla) — на /<категорія>/<послуга>/
     * від кореня (root), четвертий — на /<послуга>/ і /<категорія>/ від кореня (slug). Усі схеми в індексі Google,
     * тому вибір — параметр app.catalog.url_scheme, а не константа в атрибутах контролера.
     */
    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $this->configureRoutesDefaults($routes);

        $scheme = (string) $this->container->getParameter('app.catalog.url_scheme');
        if (!\in_array($scheme, ['flat', 'nested', 'root', 'slug'], true)) {
            throw new \InvalidArgumentException(sprintf('app.catalog.url_scheme: очікується flat, nested, root або slug, отримано «%s».', $scheme));
        }
        // префікс блогу стає сегментом маршрутів (/%app.blog_prefix%/…): лише [a-z0-9-] і не інший фіксований розділ
        $blog = (string) $this->container->getParameter('app.blog_prefix');
        if (!preg_match('/^[a-z0-9-]+$/', $blog)) {
            throw new \InvalidArgumentException(sprintf('app.blog_prefix: очікується сегмент [a-z0-9-] (blog, news…), отримано «%s».', $blog));
        }
        if (\in_array($blog, [...array_diff(CatalogUrls::RESERVED_SEGMENTS, ['blog', 'news']), ...$this->container->getParameter('app.locales')], true)) {
            throw new \InvalidArgumentException(sprintf('app.blog_prefix: «%s» — зарезервований сегмент іншого розділу сайту.', $blog));
        }
        // розділи статей: ключі, унікальні незарезервовані префікси, типовий розділ (PostSections)
        $default = $this->container->getParameter('app.post_section_default');
        $default = \is_string($default) ? $default : null;
        $sections = (array) $this->container->getParameter('app.post_sections');
        $locales = $this->container->getParameter('app.locales');
        $calculatorSegment = CalculatorRoutes::firstSegment($this->container->getParameter('app.calculator.path'));
        PostSections::validate($sections, $default, $locales, array_filter([$calculatorSegment]));

        $districts = (string) $this->container->getParameter('app.districts_prefix');
        if (!preg_match('/\A[a-z0-9-]+\z/', $districts)) {
            throw new \InvalidArgumentException(sprintf('app.districts_prefix: очікується сегмент [a-z0-9-], отримано «%s».', $districts));
        }
        $reserved = [
            ...array_diff(CatalogUrls::RESERVED_SEGMENTS, ['districts']),
            ...$locales,
            $blog,
            ...(new PostSections($sections, $default, $blog))->prefixes(),
            $calculatorSegment,
        ];
        if (\in_array($districts, $reserved, true)) {
            throw new \InvalidArgumentException(sprintf('app.districts_prefix: «%s» — зарезервований сегмент іншого розділу сайту.', $districts));
        }
        $routes->import($this->getConfigDir().'/routes/catalog/'.$scheme.'.yaml');
        // калькулятор: адреса з паку або типова за режимом (CalculatorRoutes через CalculatorRouteLoader); тут лише валідація параметра
        CalculatorRoutes::normalizePath($this->container->getParameter('app.calculator.path'));
        $routes->import('.', 'calculator');
        // маршрути розширень паку: config/routes.yaml (чи .php) у репо розширення
        foreach ($this->extensions()?->routeFiles() ?? [] as $file) {
            $routes->import($file);
        }
    }

    /**
     * Мови розгортання (app.locales): маршрути оголошені як uk без префікса + /ru/; інший набір мов переписує зібрану
     * колекцію тут, після всіх імпортів (у configureRoutes її ще нема). При [uk, ru] — та сама колекція без змін.
     * Деталі — App\ServiceSite\LocalizedRoutes.
     */
    public function loadRoutes(LoaderInterface $loader): RouteCollection
    {
        /** @var list<string> $locales */
        $locales = $this->container->getParameter('app.locales');

        $routes = LocalizedRoutes::apply($this->loadRoutesDefaults($loader), $locales);
        // app.fixed_pages.<ключ>: false — маршрут розділу не збігається (умова false), і роутер іде далі, до сторінки
        // app.pages з тим самим слагом (перенесений сайт, де /faq/ — звичайна сторінка); її нема — 404, як і було.
        // Генерація адреси (path('sv_faq')) лишається робочою.
        /** @var array<string, mixed> $fixed */
        $fixed = $this->container->getParameter('app.fixed_pages');
        $off = array_map(static fn (string $k): string => 'sv_' . $k, array_keys(array_filter($fixed, static fn ($v): bool => $v === false)));
        foreach ($routes->all() as $name => $route) {
            if (\in_array($route->getDefault('_canonical_route') ?? $name, $off, true)) {
                $route->setCondition('false');
            }
        }

        return $routes;
    }
}

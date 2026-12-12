<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AdminApi\ThemeTemplateGuard;
use App\Entity\ServiceCity;
use App\Entity\ServiceSite;
use App\Entity\User;
use App\Tests\Support\ExtensionFixture;
use App\Tests\Support\ExtensionKernel;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Process\Process;
use Symfony\Component\Routing\RouterInterface;
use Twig\Environment;

/**
 * Розширення паку (config/site/extensions.php, bin/site deploy): додатковий бандл сайту з окремого репо. Фікстура —
 * tests/Fixtures/extension-reports (сервіс, маршрут адмінки, шаблон, функція Twig, міграція) у тимчасовій теці.
 * Файла розширень нема — ядро як було; є — бандл, його конфіг із паку, маршрути й міграції; живі шаблони під
 * theme:write функцій розширення не отримують; реліз без розширення після нього (rollback) працює.
 */
final class SiteExtensionsTest extends HttpKernelTestCase
{
    private const string MIGRATION = 'Acme\\Reports\\Migrations\\Version20261210000000';

    private string $root;
    private string $apex;
    private string $adminHost;
    private string $email;
    private string $password;
    private ?int $siteId = null;

    protected static function getKernelClass(): string
    {
        return ExtensionKernel::class;
    }

    protected function setUp(): void
    {
        // одна тека на процес: клас бандла, раз завантажений, лишається з тим самим шляхом файла (AbstractBundle::getPath)
        $this->root = sys_get_temp_dir() . '/se-ext-' . getmypid();
        $tag = bin2hex(random_bytes(3));
        $this->apex = 'ci-ext-' . $tag . '.test';
        $this->adminHost = 'admin.' . $this->apex;
        $this->email = 'ci-ext-' . $tag . '@example.test';
        $this->password = bin2hex(random_bytes(8));
        $_SERVER['ADMIN_HOST'] = $_ENV['ADMIN_HOST'] = $this->adminHost;
        putenv('ADMIN_HOST=' . $this->adminHost);
    }

    protected function tearDown(): void
    {
        self::ensureKernelShutdown();
        ExtensionKernel::$root = null;
        self::bootKernel();
        $em = $this->em();
        if ($this->siteId !== null && ($site = $em->find(ServiceSite::class, $this->siteId)) !== null) {
            $em->remove($site);
        }
        if (($user = $em->getRepository(User::class)->findOneBy(['email' => $this->email])) !== null) {
            $em->remove($user);
        }
        $em->flush();
        $db = static::getContainer()->get(Connection::class);
        $db->executeStatement('DROP TABLE IF EXISTS acme_report');
        $db->executeStatement('DELETE FROM doctrine_migration_versions WHERE version = ?', [self::MIGRATION]);
        ExtensionFixture::remove($this->root);
        @rmdir($this->root . '/config/site');
        @rmdir($this->root . '/config');
        @rmdir($this->root);
        unset($_SERVER['ADMIN_HOST'], $_ENV['ADMIN_HOST']);
        putenv('ADMIN_HOST');
        parent::tearDown();
    }

    public function testWithoutExtensionsFileKernelHasEngineBundlesOnly(): void
    {
        $kernel = self::bootKernel();

        $engine = [];
        foreach (require \dirname(__DIR__, 2) . '/config/bundles.php' as $class => $envs) {
            if ($envs['all'] ?? $envs['test'] ?? false) {
                $engine[] = $class;
            }
        }
        // BundleAdapter — службові обгортки Symfony (саме ядро тощо), вони в рушії й без розширень
        $classes = array_values(array_filter(array_map(static fn ($b): string => $b::class, $kernel->getBundles()), static fn (string $c): bool => !str_ends_with($c, '\\BundleAdapter')));
        self::assertSame($engine, $classes, 'бандли — лише config/bundles.php рушія');
        self::assertNull(static::getContainer()->get(RouterInterface::class)->getRouteCollection()->get('acme_reports_index'));
        self::assertFalse(static::getContainer()->has('Acme\\Reports\\ReportCounter'));
    }

    /**
     * Веб-сервер не викликає Kernel::boot(): перший запит іде через handle() → preBoot(), і список бандлів береться з кешу.
     * Автозавантажувач розширення має бути готовий до цього — інакше «Class …Bundle not found» на кожному запиті, хоча
     * консоль і тести (вони йдуть через boot()) працюють. Чистий процес: тут клас бандла вже завантажений.
     */
    public function testFirstWebRequestInFreshProcessLoadsExtensionBundle(): void
    {
        $this->install();
        $script = escapeshellarg(\dirname(__DIR__) . '/Support/extension-handle.php');
        $root = escapeshellarg($this->root);

        exec(escapeshellarg(\PHP_BINARY) . " $script $root boot 2>&1", $warm, $warmCode);
        self::assertSame(0, $warmCode, "прогрів кешу: " . implode("\n", $warm));

        exec(escapeshellarg(\PHP_BINARY) . " $script $root handle 2>&1", $out, $code);
        $text = implode("\n", $out);
        self::assertSame(0, $code, "перший запит без boot(): $text");
        self::assertStringContainsString('ReportsBundle', $text, 'бандл розширення завантажено на веб-шляху');
        self::assertMatchesRegularExpression('/status \d{3}/', $text, 'запит дав відповідь, а не фатальну помилку');
    }

    public function testBundleServiceConfigRouteAndTemplateFromExtension(): void
    {
        $this->install();
        $kernel = self::bootKernel();

        self::assertArrayHasKey('ReportsBundle', $kernel->getBundles(), 'бандл розширення зареєстровано');
        $counter = static::getContainer()->get('Acme\\Reports\\ReportCounter');
        self::assertSame(ExtensionFixture::TITLE, $counter->title(), 'конфіг із паку (config/extensions/reports.yaml) дійшов до бандла');
        self::assertSame('/admin/reports', static::getContainer()->get(RouterInterface::class)->getRouteCollection()->get('acme_reports_index')?->getPath());
        self::assertTrue(static::getContainer()->get(Environment::class)->getLoader()->exists('@Reports/index.html.twig'));
    }

    public function testMigrationOfExtensionRunsAndAdminPageWorks(): void
    {
        $this->install();
        self::bootKernel();

        self::assertSame(0, $this->migrate(), 'doctrine:migrations:migrate релізу з розширенням');
        $db = static::getContainer()->get(Connection::class);
        self::assertContains('acme_report', $db->createSchemaManager()->listTableNames(), 'таблиця розширення створена');
        $db->executeStatement("INSERT INTO acme_report (name) VALUES ('a'), ('b')");

        self::assertStringContainsString('/login', (string) $this->http('GET', 'https://' . $this->adminHost . '/admin/reports')->headers->get('Location'), 'маршрут адмінки за входом');
        $this->site();
        $this->login($this->adminHost, $this->email, $this->password);
        $page = $this->http('GET', 'https://' . $this->adminHost . '/admin/reports');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('<h1 class="reports-title">' . ExtensionFixture::TITLE . '</h1>', (string) $page->getContent());
        self::assertStringContainsString('<p class="reports-total">2</p>', (string) $page->getContent(), 'шаблон і функція Twig розширення');
    }

    public function testRollbackToReleaseWithoutExtensionKeepsSiteAndMigrateWorking(): void
    {
        $this->install();
        self::bootKernel();
        self::assertSame(0, $this->migrate());

        // відкат: реліз без розширення (файла нема), у БД лишились таблиця й запис про «невідому» міграцію
        self::ensureKernelShutdown();
        ExtensionKernel::$root = null;
        self::bootKernel();
        self::assertSame(0, $this->migrate(), 'migrate попереднього релізу не падає на виконаній міграції розширення');
        self::assertContains('acme_report', static::getContainer()->get(Connection::class)->createSchemaManager()->listTableNames(), 'таблиця розширення лишилась');
        $this->site();
        self::assertSame(200, $this->http('GET', 'https://' . $this->apex . '/')->getStatusCode());
        self::assertSame(404, $this->http('GET', 'https://' . $this->adminHost . '/admin/reports')->getStatusCode(), 'маршруту розширення в релізі без нього нема');
    }

    public function testLiveTemplateCannotUseExtensionTwig(): void
    {
        $this->install();
        self::bootKernel();
        self::assertNotNull(static::getContainer()->get(Environment::class)->getFunction('reports_total'), 'функція розширення в Twig є');
        $guard = static::getContainer()->get(ThemeTemplateGuard::class);

        self::assertNotSame([], $guard->check('services/home.html.twig', '{{ reports_total() }}'), 'функція Twig розширення — відмова');
        self::assertNotSame([], $guard->check('services/home.html.twig', "{% include '@Reports/index.html.twig' %}"), 'шаблон розширення — відмова');
        self::assertSame([], $guard->check('services/home.html.twig', '{{ site_brand() }}'), 'функції рушія — як були');
    }

    public function testMissingBundleClassStopsKernelWithExtensionName(): void
    {
        $this->install('Acme\\Reports\\NopeBundle');

        try {
            self::bootKernel();
            self::fail('ядро піднялось без класу бандла');
        } catch (\LogicException $e) {
            self::assertStringContainsString('reports', $e->getMessage());
            self::assertStringContainsString('Acme\\Reports\\NopeBundle', $e->getMessage());
        }
    }

    public function testDoctorScriptReportsBundleLoadedOrNot(): void
    {
        $this->install();
        $out = $this->doctor();
        self::assertSame("ext.reports=ref=v1.0.0 sha=aaaaaaaaaaaa bundle=Acme\\Reports\\ReportsBundle loaded=yes\n", $out);

        $this->install('Acme\\Reports\\NopeBundle');
        self::assertSame("ext.reports=ref=v1.0.0 sha=aaaaaaaaaaaa bundle=Acme\\Reports\\NopeBundle loaded=no\n", $this->doctor());
    }

    private function install(string $bundle = ExtensionFixture::BUNDLE): void
    {
        self::ensureKernelShutdown();
        ExtensionFixture::install($this->root, $bundle);
        ExtensionKernel::$root = $this->root;
    }

    private function migrate(): int
    {
        $app = new Application(static::$kernel ?? throw new \LogicException('bootKernel() спершу'));
        $tester = new CommandTester($app->find('doctrine:migrations:migrate'));

        return $tester->execute(['--allow-no-migration' => true], ['interactive' => false]);
    }

    private function doctor(): string
    {
        $process = new Process([\PHP_BINARY, \dirname(__DIR__, 2) . '/bin/site-extensions.php', $this->root]);
        $process->mustRun();

        return $process->getOutput();
    }

    private function site(): void
    {
        $em = $this->em();
        $site = (new ServiceSite())->setSlug('ci-ext-' . substr($this->apex, 7, 6))->setName('CI Ext')->setApexDomain($this->apex);
        $em->persist($site);
        $em->persist((new ServiceCity())->setSite($site)->setHost($this->apex)->setSlug('main')->setIsApex(true)->setNameNomUk('Головне'));
        $user = (new User())->setEmail($this->email)->setRoles(['ROLE_ADMIN']);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, $this->password));
        $em->persist($user);
        $em->flush();
        $this->siteId = (int) $site->getId();
        $em->clear();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}

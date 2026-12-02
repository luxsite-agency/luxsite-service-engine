<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServicePage;
use App\Tests\Support\PageViewKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Свій шаблон окремої сторінки (02.12.2026): template «view:<ключ>» — сторінку рендерить services/page/view/<ключ>.html.twig
 * з паку (зазвичай extends show і свої блоки: розмітка калькулятора, свій JS у block javascripts). Нема файлу — звичайна сторінка.
 */
final class PageViewTest extends SeoTestCase
{
    protected static function getKernelClass(): string
    {
        return PageViewKernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $em = $this->em();
        $em->persist((new ServicePage())->setSite($this->site())->setSlugUk('benefit-calculator')->setTemplate('view:calc')
            ->setTitleEn('Benefit calculator')->setH1En('NY benefit calculator')->setDescEn('<p>Enter your wage.</p>')
            ->setTitleRu('Калькулятор')->setDescRu('<p>Введите зарплату.</p>'));
        $em->persist((new ServicePage())->setSite($this->site())->setSlugUk('no-view')->setTemplate('view:missing')
            ->setTitleEn('No view')->setDescEn('<p>Plain text.</p>'));
        $em->flush();
        $em->clear();
    }

    /** @return array{0: int, 1: string} */
    private function get(string $path): array
    {
        $r = $this->http('GET', 'https://' . $this->apex . $path);

        return [$r->getStatusCode(), (string) $r->getContent()];
    }

    public function testViewTemplateRendersPageWithOwnMarkupAndScript(): void
    {
        [$status, $html] = $this->get('/benefit-calculator/');
        self::assertSame(200, $status);
        self::assertStringContainsString('<form id="calc-form" data-locale="en">', $html);
        self::assertStringContainsString('<script src="/assets/calc.en.js" defer></script>', $html);
        self::assertMatchesRegularExpression('~<h1[^>]*>\s*NY benefit calculator\s*</h1>~', $html, 'решта сторінки — з шаблону рушія');
        self::assertStringContainsString('Enter your wage.', $html);
        self::assertStringContainsString('hreflang="ru-UA" href="https://' . $this->apex . '/ru/benefit-calculator/"', $html);

        [$status, $ru] = $this->get('/ru/benefit-calculator/');
        self::assertSame(200, $status);
        self::assertStringContainsString('<script src="/assets/calc.ru.js" defer></script>', $ru);
    }

    public function testMissingViewFallsBackToPage(): void
    {
        [$status, $html] = $this->get('/no-view/');
        self::assertSame(200, $status);
        self::assertStringContainsString('Plain text.', $html);
        self::assertStringNotContainsString('calc-form', $html);
    }

    public function testSeedAcceptsViewAndRejectsBadKey(): void
    {
        $dir = sys_get_temp_dir() . '/seed-view-' . $this->s;
        @mkdir($dir . '/content', 0o777, true);
        $file = $dir . '/content/seed.yaml';
        $app = new Application(static::$kernel);
        $app->setAutoExit(false);
        try {
            foreach (['view:calc' => 0, 'view:Bad Key' => 1] as $template => $code) {
                file_put_contents($file, "site: {slug: seed-view-{$this->s}, name: 'Seed view', apex: view-{$this->s}.example}\n"
                    . "cities:\n  - {slug: main, host: view-{$this->s}.example, apex: true, name_nom_uk: 'NY', name_nom_en: 'NY'}\n"
                    . "pages:\n  - {slug: calc-{$this->s}, title_en: Calc, template: '$template'}\n");
                self::assertSame($code, $app->run(new ArrayInput(['command' => 'app:site:seed', 'file' => $file]), $out = new BufferedOutput()), $template . ': ' . $out->fetch());
            }
            $this->em()->clear();
            self::assertSame('view:calc', $this->em()->getRepository(ServicePage::class)->findOneBy(['slugUk' => 'calc-' . $this->s])?->getTemplate());
        } finally {
            $this->em()->getConnection()->executeStatement('DELETE FROM service_site WHERE slug = ?', ['seed-view-' . $this->s]);
            @unlink($file);
            @rmdir($dir . '/content');
            @rmdir($dir);
        }
    }

    public function testEntityKindAndKey(): void
    {
        $page = (new ServicePage())->setTemplate('view:calc');
        self::assertSame('view', $page->templateKind());
        self::assertSame('calc', $page->viewKey());
        self::assertNull($page->formKey());
        self::assertNull((new ServicePage())->setTemplate('form:lead')->viewKey());
        self::assertSame(1, preg_match(ServicePage::TEMPLATE_PATTERN, 'view:settlement-calc_2'));
        self::assertSame(0, preg_match(ServicePage::TEMPLATE_PATTERN, 'view:../x'));
        self::assertNull((new ServicePage())->setTemplate('view:../../base')->viewKey(), 'ключ повз валідацію — не шлях');
    }
}

<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceCategory;
use App\Entity\ServiceItem;
use App\Entity\ServicePage;
use App\Tests\Support\EnEsRuKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Розгортання [en, es, ru] (02.12.2026): es — мова з власними колонками без фолбеку, як en. Сторінка й послуга існують
 * іспанською лише з title_es: /es/<слаг>/ — 200 з <html lang="es"> і hreflang усіх мов; без перекладу — 404 і без hreflang es.
 * Мова поза розгортанням (/de/…) — 404.
 */
final class SpanishLocaleTest extends SeoTestCase
{
    protected static function getKernelClass(): string
    {
        return EnEsRuKernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $em = $this->em();
        $em->find(ServiceCategory::class, $this->categoryId)
            ->setTitleEn('Benefits')->setTitleEs('Beneficios')->setTitleRu('Пособия');
        $em->find(ServiceItem::class, $this->itemId)
            ->setTitleEn('Weekly benefit')->setTitleEs('Beneficio semanal')->setSlugEs('beneficio-semanal')->setTitleRu('Еженедельное пособие')
            ->setDescEs('<p>Texto en español.</p>');
        $em->persist((new ServicePage())->setSite($this->site())->setSlugUk('benefits-guide')
            ->setTitleEn('Benefits & payments')->setH1En('Benefits and payments in New York')->setDescEn('<p>English text.</p>')
            ->setTitleEs('Beneficios y pagos')->setH1Es('Beneficios y pagos en Nueva York')->setDescEs('<p>Texto en español.</p>')
            ->setMetaTitleEs('Beneficios | Guía')->setMetaDescEs('Descripción en español')
            ->setTitleRu('Пособия и выплаты')->setDescRu('<p>Русский текст.</p>'));
        $em->persist((new ServicePage())->setSite($this->site())->setSlugUk('english-only')
            ->setTitleEn('English only')->setDescEn('<p>Only English.</p>')->setTitleRu('Только английский'));
        $em->flush();
        $em->clear();
    }

    /** @return array{0: int, 1: string} */
    private function get(string $path): array
    {
        $r = $this->http('GET', 'https://' . $this->apex . $path);

        return [$r->getStatusCode(), (string) $r->getContent()];
    }

    public function testSpanishPageWithAllAlternates(): void
    {
        [$status, $html] = $this->get('/es/benefits-guide/');
        self::assertSame(200, $status);
        self::assertStringContainsString('<html lang="es"', $html);
        self::assertMatchesRegularExpression('~<h1[^>]*>\s*Beneficios y pagos en Nueva York\s*</h1>~', $html);
        self::assertStringContainsString('Texto en español.', $html);
        self::assertStringContainsString('<title>Beneficios | Guía', $html);
        self::assertStringNotContainsString('English text.', $html);
        foreach (['en' => '/benefits-guide/', 'es' => '/es/benefits-guide/', 'ru' => '/ru/benefits-guide/', 'x-default' => '/benefits-guide/'] as $lang => $path) {
            self::assertStringContainsString('<link rel="alternate" hreflang="' . $lang . '" href="https://' . $this->apex . $path . '">', $html, $lang);
        }
        self::assertStringContainsString('<link rel="canonical" href="https://' . $this->apex . '/es/benefits-guide/">', $html);
        self::assertSame(0, substr_count($html, '<!--'), 'es-сторінка без HTML-коментарів');

        [$status, $en] = $this->get('/benefits-guide/');
        self::assertSame(200, $status);
        self::assertStringContainsString('<html lang="en"', $en);
        self::assertStringContainsString('hreflang="es" href="https://' . $this->apex . '/es/benefits-guide/"', $en);
        [$status, $ru] = $this->get('/ru/benefits-guide/');
        self::assertSame(200, $status);
        self::assertStringContainsString('Русский текст.', $ru);
    }

    public function testPageWithoutSpanishIsNotSpanish(): void
    {
        self::assertSame(404, $this->get('/es/english-only/')[0], 'es-адреса без перекладу');
        [$status, $html] = $this->get('/english-only/');
        self::assertSame(200, $status);
        self::assertStringNotContainsString('hreflang="es"', $html);
        self::assertStringContainsString('hreflang="ru"', $html);
    }

    public function testLocaleOutsideDeploymentIs404(): void
    {
        self::assertSame(404, $this->get('/de/benefits-guide/')[0]);
        self::assertSame(404, $this->get('/uk/benefits-guide/')[0]);
    }

    public function testSpanishCatalogItemBySpanishSlug(): void
    {
        [$status, $html] = $this->get('/es/beneficio-semanal/');
        self::assertSame(200, $status);
        self::assertStringContainsString('Beneficio semanal', $html);
        self::assertStringContainsString('<html lang="es"', $html);
        // slug_es заведено після створення послуги: стара es-адреса (з uk-слага) — авто-301 на нову, не друга жива адреса
        $r = $this->http('GET', 'https://' . $this->apex . '/es/item-' . $this->s . '/');
        self::assertSame(301, $r->getStatusCode());
        self::assertStringEndsWith('/es/beneficio-semanal/', (string) $r->headers->get('Location'));
    }

    public function testSitemapHasSpanishUrls(): void
    {
        [$status, $xml] = $this->get('/sitemap.xml');
        self::assertSame(200, $status);
        self::assertStringContainsString('https://' . $this->apex . '/es/benefits-guide/', $xml);
        self::assertStringContainsString('https://' . $this->apex . '/es/beneficio-semanal/', $xml);
        self::assertStringNotContainsString('/es/english-only/', $xml);
    }

    /** Seed на [en, es, ru]: *_es і slug_es пишуться; скаляр extra — усіма мовами розгортання, бо ru тут не має uk, на який падати */
    public function testSeedSpanishFieldsAndScalarExtraForAllLocales(): void
    {
        $dir = sys_get_temp_dir() . '/seed-es-' . $this->s;
        @mkdir($dir . '/content', 0o777, true);
        $file = $dir . '/content/seed.yaml';
        file_put_contents($file, "site: {slug: seed-es-{$this->s}, name: 'Seed es', apex: es-{$this->s}.example}\n"
            . "cities:\n  - {slug: main, host: es-{$this->s}.example, apex: true, name_nom_uk: 'NY', name_nom_en: 'New York'}\n"
            . "pages:\n  - {slug: guide-{$this->s}, title_en: Guide, title_es: Guía, slug_es: guia-{$this->s}, title_ru: Гид, h1_es: Guía H1,"
            . " body_es: '<p>Texto</p>', extra: {reviewed: '2026-10-07', note: {en: Note, es: Nota, ru: Заметка}}}\n");
        $app = new Application(static::$kernel);
        $app->setAutoExit(false);
        try {
            self::assertSame(0, $app->run(new ArrayInput(['command' => 'app:site:seed', 'file' => $file]), $out = new BufferedOutput()), $out->fetch());
            $this->em()->clear();
            $page = $this->em()->getRepository(ServicePage::class)->findOneBy(['slugUk' => 'guide-' . $this->s]);
            self::assertNotNull($page);
            self::assertSame('Guía', $page->getTitleEs());
            self::assertSame('guia-' . $this->s, $page->getSlugEs());
            self::assertSame('Guía H1', $page->getH1Es());
            self::assertSame('<p>Texto</p>', $page->getDescEs());
            foreach (['en', 'es', 'ru'] as $l) {
                self::assertSame('2026-10-07', $page->extraValue('reviewed', $l), "скаляр extra мовою $l");
            }
            self::assertSame('Nota', $page->extraValue('note', 'es'));
            self::assertSame('Заметка', $page->extraValue('note', 'ru'));
        } finally {
            $this->em()->getConnection()->executeStatement('DELETE FROM service_site WHERE slug = ?', ['seed-es-' . $this->s]);
            @unlink($file);
            @rmdir($dir . '/content');
            @rmdir($dir);
        }
    }
}

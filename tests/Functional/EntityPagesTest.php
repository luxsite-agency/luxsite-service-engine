<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceTeamMember;
use App\Entity\ServiceWork;
use App\Repository\ServiceWorkRepository;
use App\Tests\Support\EntityPagesKernel;

/**
 * Публічні сторінки записів (app.entity_pages): кейс ServiceWork — /case/<slug>/, майстер ServiceTeamMember —
 * /member/<slug>/. Запис без slug сторінки не має й лишається кадром галереї; noindex ховає з sitemap.
 */
final class EntityPagesTest extends SeoTestCase
{
    protected function tearDown(): void
    {
        // кейс без міста не зникає каскадом разом із сайтом
        $this->db()->executeStatement('DELETE FROM service_work WHERE slug_uk = ?', ['all-cities-' . $this->s]);
        parent::tearDown();
    }

    protected static function getKernelClass(): string
    {
        return EntityPagesKernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $em = $this->em();
        $city = $this->city($this->apexCityId);
        $em->persist((new ServiceWork())->setCity($city)->setTitleUk('Кейс один')->setTitleEn('Case One')->setTitleRu('Кейс один')
            ->setSlugUk('case-one-' . $this->s)->setSlugRu('kejs-odin-' . $this->s)->setH1En('Case One H1')->setMetaTitleEn('Case One | SEO')->setActive(true));
        $em->persist((new ServiceWork())->setCity($city)->setTitleUk('Кейс без сторінки')->setTitleEn('Gallery shot')->setActive(true));
        $em->persist((new ServiceWork())->setCity($city)->setTitleUk('Прихований')->setTitleEn('Hidden case')
            ->setSlugUk('secret-case-' . $this->s)->setNoindex(true)->setActive(true));
        $em->persist((new ServiceTeamMember())->setCity($city)->setNameUk('Іван')->setNameEn('Ivan')->setNameRu('Иван')
            ->setSlugUk('ivan-' . $this->s)->setActive(true));
        $em->flush();
        $em->clear();
    }

    /** @return array{0: int, 1: string, 2: array<string, mixed>} */
    private function get(string $path): array
    {
        $r = $this->http('GET', 'https://' . $this->apex . $path);

        return [$r->getStatusCode(), (string) $r->getContent(), $r->headers->all()];
    }

    public function testWorkPageRendersWithOwnSeoAndHreflang(): void
    {
        [$status, $html] = $this->get('/case/case-one-' . $this->s . '/');
        self::assertSame(200, $status);
        self::assertMatchesRegularExpression('~<h1[^>]*>\s*Case One H1\s*</h1>~', $html);
        self::assertStringContainsString('<title>Case One | SEO</title>', $html);
        self::assertStringContainsString('hreflang="ru-UA" href="https://' . $this->apex . '/ru/case/kejs-odin-' . $this->s . '/"', $html);
    }

    public function testRussianAddressUsesRussianSlug(): void
    {
        [$status, $html] = $this->get('/ru/case/kejs-odin-' . $this->s . '/');
        self::assertSame(200, $status);
        self::assertStringContainsString('Кейс один', $html);
    }

    public function testMemberPage(): void
    {
        [$status, $html] = $this->get('/member/ivan-' . $this->s . '/');
        self::assertSame(200, $status);
        self::assertStringContainsString('Ivan', $html);
    }

    public function testWrongPrefixOrUnknownSlugIsNotFound(): void
    {
        self::assertSame(404, $this->get('/member/case-one-' . $this->s . '/')[0], 'кейс під префіксом команди');
        self::assertSame(404, $this->get('/case/nope-' . $this->s . '/')[0]);
        // запис без slug адреси не має: його назва-слаг не відкривається
        self::assertSame(404, $this->get('/case/gallery-shot/')[0]);
    }

    public function testNoindexPageSendsHeaderAndIsOutOfSitemap(): void
    {
        [$status, , $headers] = $this->get('/case/secret-case-' . $this->s . '/');
        self::assertSame(200, $status);
        self::assertStringContainsString('noindex', strtolower(implode(',', $headers['x-robots-tag'] ?? [])));

        [, $xml] = $this->get('/sitemap.xml');
        self::assertStringContainsString('/case/case-one-' . $this->s . '/', $xml);
        self::assertStringContainsString('/member/ivan-' . $this->s . '/', $xml);
        self::assertStringNotContainsString('secret-case-' . $this->s, $xml);
    }

    public function testGalleryKeepsCaseAndLinksToItsPage(): void
    {
        $city = $this->city($this->apexCityId);
        /** @var ServiceWorkRepository $repo */
        $repo = $this->em()->getRepository(ServiceWork::class);
        $titles = array_map(static fn (ServiceWork $w): string => $w->getTitleUk(), $repo->findForCity($city));
        self::assertContains('Кейс без сторінки', $titles);
        self::assertContains('Кейс один', $titles);

        $em = $this->em();
        $em->createQuery('UPDATE ' . ServiceWork::class . ' w SET w.imageName = :i')->execute(['i' => 'x.jpg']);
        $em->clear();
        [$status, $html] = $this->get('/');
        self::assertSame(200, $status);
        self::assertStringContainsString('href="/case/case-one-' . $this->s . '/"', $html);
    }

    public function testCaseWithoutCityIsCanonicalOnApexAndOnlyInApexSitemap(): void
    {
        $em = $this->em();
        $em->persist((new ServiceWork())->setTitleUk('Усюди')->setTitleEn('Everywhere')->setSlugUk('all-cities-' . $this->s)->setActive(true));
        $em->flush();
        $em->clear();
        $path = '/case/all-cities-' . $this->s . '/';

        $r = $this->http('GET', 'https://' . $this->branch . $path);
        self::assertSame(200, $r->getStatusCode());
        self::assertStringContainsString('<link rel="canonical" href="https://' . $this->apex . $path . '">', (string) $r->getContent());
        self::assertStringNotContainsString($path, (string) $this->http('GET', 'https://' . $this->branch . '/sitemap.xml')->getContent());
        self::assertStringContainsString($path, $this->get('/sitemap.xml')[1]);
    }

    public function testSlugClashAcrossCitiesAndLocaleFallbackIsRejected(): void
    {
        $validator = self::getContainer()->get('validator');
        $paths = static fn (object $o): array => array_map(static fn ($v): string => $v->getPropertyPath(), iterator_to_array($validator->validate($o)));

        $everywhere = (new ServiceWork())->setTitleUk('Для всіх')->setSlugUk('case-one-' . $this->s)->setActive(true);
        self::assertContains('slugUk', $paths($everywhere), 'кейс без міста проти кейса конкретного міста');

        $fallback = (new ServiceWork())->setCity($this->city($this->apexCityId))->setTitleUk('Фолбек')
            ->setSlugUk('kejs-odin-' . $this->s)->setActive(true);
        self::assertContains('slugUk', $paths($fallback), 'ru-адреса цього (з uk) збігається з slugRu іншого');

        $other = (new ServiceWork())->setCity($this->city($this->branchCityId))->setTitleUk('Філія')->setSlugUk('case-one-' . $this->s)->setActive(true);
        self::assertSame([], $paths($other), 'той самий слаг в іншому місті дозволено');
    }

    public function testDuplicateSlugInSameCityIsRejected(): void
    {
        $city = $this->city($this->apexCityId);
        $validator = self::getContainer()->get('validator');
        $dup = (new ServiceWork())->setCity($city)->setTitleUk('Дубль')->setSlugUk('case-one-' . $this->s)->setActive(true);
        $paths = array_map(static fn ($v): string => $v->getPropertyPath(), iterator_to_array($validator->validate($dup)));
        self::assertContains('slugUk', $paths, 'той самий слаг uk у місті для кейсів заборонено');

        $member = (new ServiceTeamMember())->setCity($city)->setNameUk('Дубль')->setSlugUk('ivan-' . $this->s)->setActive(true);
        $paths = array_map(static fn ($v): string => $v->getPropertyPath(), iterator_to_array($validator->validate($member)));
        self::assertContains('slugUk', $paths, 'і для команди');
    }

    public function testEmptyMetaTitleFallsBackToRecordTitle(): void
    {
        $em = $this->em();
        $em->persist((new ServiceWork())->setCity($this->city($this->apexCityId))->setTitleUk('Порожній мета')->setMetaTitleUk('')->setMetaDescUk('')
            ->setSlugUk('empty-meta-' . $this->s)->setActive(true));
        $em->flush();
        $em->clear();
        [$status, $html] = $this->get('/case/empty-meta-' . $this->s . '/');
        self::assertSame(200, $status);
        self::assertStringContainsString('Порожній мета', $html);
        self::assertDoesNotMatchRegularExpression('~<title>\s*</title>~', $html, 'порожній метазаголовок не дає порожній <title>');
    }
}

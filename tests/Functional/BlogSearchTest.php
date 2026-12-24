<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceCity;
use App\Entity\ServicePost;
use App\Entity\ServicePostTag;
use App\Entity\ServiceSite;
use App\Repository\ServicePostRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Пошук по блогу контентного бренду (/search/?q=) і популярні теги (sv_popular_tags).
 */
final class BlogSearchTest extends HttpKernelTestCase
{
    private const SLUG = 'ci-blog-search';

    private string $host;
    private int $siteId = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $em = $this->em();
        $em->getConnection()->executeStatement('DELETE FROM service_site WHERE slug = ?', [self::SLUG]);
        $this->host = self::SLUG . '-' . bin2hex(random_bytes(3)) . '.example';
        $site = (new ServiceSite())->setSlug(self::SLUG)->setName('CI search')->setApexDomain($this->host)->setMode(ServiceSite::MODE_CONTENT)->setBlogPrefix('novyny');
        $em->persist($site);
        $em->persist((new ServiceCity())->setSite($site)->setHost($this->host)->setSlug('main')->setIsApex(true)->setNameNomUk('Київ'));
        $em->flush();
        $this->siteId = (int) $site->getId();
    }

    protected function tearDown(): void
    {
        $this->em()->getConnection()->executeStatement('DELETE FROM service_site WHERE id = ?', [$this->siteId]);
        parent::tearDown();
    }

    public function testSearchWordsNormalisation(): void
    {
        self::assertSame([], ServicePostRepository::searchWords(' a '), 'коротший за 2 символи — порожньо');
        self::assertSame(['дрифт', 'шини'], ServicePostRepository::searchWords("  дрифт \n  шини "));
        self::assertCount(ServicePostRepository::SEARCH_MAX_WORDS, ServicePostRepository::searchWords('a1 b2 c3 d4 e5 f6 g7 h8'));
    }

    public function testSearchFindsByTitleLeadAndTextAllWords(): void
    {
        $this->post('p1', 'Дрифт на Хортиці', null, '<p>Змагання</p>', '-3 days');
        $this->post('p2', 'Нові шини', 'Огляд літніх шин для дрифту', '<p>Тест</p>', '-2 days');
        $this->post('p3', 'Ремонт', null, '<p>Заміна шини й дрифт-кіт</p>', '-1 day');
        $off = $this->post('p4', 'Дрифт приховано', null, '<p>шини</p>', '-1 day');
        $off->setActive(false);
        $this->post('p5', 'Дрифт майбутнього', null, '<p>шини</p>', '+2 days');
        $this->em()->flush();
        $this->em()->clear();

        $repo = $this->repo();
        $site = $this->site();
        $slugs = static fn (array $posts): array => array_map(static fn (ServicePost $p): string => $p->slug('uk'), $posts);

        self::assertSame(['p3', 'p2', 'p1'], $slugs($repo->findSearch($site, 'uk', 'ДРИФТ', 1, 10)), 'без урахування регістру, заголовок/вступ/текст, свіжі першими; неактивні й майбутні — ні');
        self::assertSame(['p3', 'p2'], $slugs($repo->findSearch($site, 'uk', 'дрифт шини', 1, 10)), 'усі слова запиту');
        self::assertSame(2, $repo->countSearch($site, 'uk', 'дрифт шини'));
        self::assertSame(['p2'], $slugs($repo->findSearch($site, 'uk', 'дрифт', 2, 1)), 'сторінка 2 по 1');
        self::assertSame([], $repo->findSearch($site, 'uk', 'x', 1, 10), 'надто короткий запит');
        self::assertSame(0, $repo->countSearch($site, 'uk', ''));
        self::assertSame([], $repo->findSearch($site, 'uk', '%', 1, 10), '% — не шаблон');
        self::assertSame([], $repo->findSearch($site, 'en', 'дрифт', 1, 10), 'інша мова — інші колонки');
    }

    public function testSearchPage(): void
    {
        $this->post('p1', 'Дрифт на Хортиці', null, '<p>Змагання</p>', '-3 days');
        $this->post('p2', 'Нові шини', null, '<p>Тест</p>', '-2 days');
        $this->em()->flush();

        $ok = $this->get('/search/?q=' . rawurlencode('дрифт'));
        self::assertSame(200, $ok->getStatusCode());
        $html = (string) $ok->getContent();
        self::assertStringContainsString('/novyny/p1/', $html);
        self::assertStringNotContainsString('/novyny/p2/', $html);
        self::assertMatchesRegularExpression('/<meta name="robots" content="noindex, follow">/', $html, 'видача не індексується');
        self::assertStringContainsString('name="q"', $html, 'форма пошуку');
        self::assertStringContainsString('value="дрифт"', $html);

        $none = (string) $this->get('/search/?q=' . rawurlencode('нічого-такого'))->getContent();
        self::assertStringContainsString('Нічого не знайдено', $none);

        self::assertSame(200, $this->get('/search/')->getStatusCode(), 'порожній запит — форма без видачі');
        self::assertSame(404, $this->get('/search/?q=' . rawurlencode('дрифт') . '&page=5')->getStatusCode(), 'за межами сторінок');
        self::assertStringNotContainsString('/search/', (string) $this->get('/sitemap.xml')->getContent(), 'у sitemap пошуку немає');
    }

    public function testSearchEscapesQueryInPage(): void
    {
        $html = (string) $this->get('/search/?q=' . rawurlencode('"><script>alert(1)</script>'))->getContent();
        self::assertStringNotContainsString('<script>alert(1)</script>', $html, 'запит екранується');
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testSearchInRussianCoversOnlyTranslatedPosts(): void
    {
        $this->post('p1', 'Дрифт на Хортиці', null, '<p>Змагання</p>', '-1 day');
        $ru = $this->post('p2', 'Нові шини', null, '<p>Тест</p>', '-2 days');
        $ru->setTitleRu('Новые шины');
        $this->em()->flush();
        $this->em()->clear();

        $repo = $this->repo();
        $slugs = static fn (array $posts): array => array_map(static fn (ServicePost $p): string => $p->slug('uk'), $posts);
        self::assertSame(['p2'], $slugs($repo->findSearch($this->site(), 'ru', 'шины', 1, 10)), 'власний ru-заголовок');
        self::assertSame([], $slugs($repo->findSearch($this->site(), 'ru', 'дрифт', 1, 10)), 'без ru-версії статті в ru-пошуку нема');
    }

    public function testSearchIsNotAvailableOnServiceBrand(): void
    {
        $em = $this->em();
        $host = 'ci-search-svc-' . bin2hex(random_bytes(3)) . '.example';
        $site = (new ServiceSite())->setSlug(self::SLUG . '-svc')->setName('CI service')->setApexDomain($host);
        $em->persist($site);
        $em->persist((new ServiceCity())->setSite($site)->setHost($host)->setSlug('main')->setIsApex(true)->setNameNomUk('Київ'));
        $em->flush();
        try {
            $kernel = static::$kernel ?? throw new \LogicException('bootKernel() спершу');
            $request = Request::create('https://' . $host . '/search/?q=test', 'GET', [], [], [], ['HTTP_USER_AGENT' => 'Mozilla/5.0 Chrome/120.0']);
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);
            self::assertSame(404, $response->getStatusCode(), 'сервісний бренд не має пошуку');
        } finally {
            $em->getConnection()->executeStatement('DELETE FROM service_site WHERE slug = ?', [self::SLUG . '-svc']);
        }
    }

    public function testPopularTags(): void
    {
        $em = $this->em();
        $site = $this->site();
        $big = $this->tag('big', 'Великий');
        $small = $this->tag('small', 'Малий');
        $empty = $this->tag('empty', 'Порожній');
        $off = $this->tag('off', 'Вимкнений');
        $off->setActive(false);
        foreach (['a' => [$big, $small, $off], 'b' => [$big], 'c' => [$big, $small]] as $slug => $tags) {
            $post = $this->post($slug, 'Стаття ' . $slug, null, '<p>t</p>', '-1 day');
            foreach ($tags as $t) {
                $post->addTag($t);
            }
        }
        $em->flush();
        $em->clear();

        $site = $this->site();
        $out = $this->repo()->findPopularTags($site, 'uk', 10);
        self::assertSame(['big' => 3, 'small' => 2], array_combine(array_map(static fn (array $r): string => $r['tag']->slug('uk'), $out), array_column($out, 'count')), 'за кількістю, без порожніх і вимкнених');
        self::assertCount(1, $this->repo()->findPopularTags($site, 'uk', 1));
        self::assertSame([], $this->repo()->findPopularTags($site, 'en', 10), 'у en тегів немає');
    }

    public function testRussianSearchRoute(): void
    {
        $this->post('p1', 'Дрифт на Хортиці', null, '<p>Змагання</p>', '-1 day')->setTitleRu('Дрифт на Хортице');
        $this->em()->flush();
        $r = $this->get('/ru/search/?q=' . rawurlencode('дрифт'));
        self::assertSame(200, $r->getStatusCode());
        $html = (string) $r->getContent();
        self::assertStringContainsString('/ru/novyny/p1/', $html, 'посилання на статтю з префіксом мови');
        self::assertStringContainsString('noindex, follow', $html);
    }

    public function testPopularTagsInTwig(): void
    {
        $big = $this->tag('big', 'Великий');
        $small = $this->tag('small', 'Малий');
        foreach (['a' => [$big, $small], 'b' => [$big]] as $slug => $tags) {
            $post = $this->post($slug, 'Стаття ' . $slug, null, '<p>t</p>', '-1 day');
            foreach ($tags as $t) {
                $post->addTag($t);
            }
        }
        $this->em()->flush();
        $dir = (string) self::getContainer()->getParameter('kernel.project_dir') . '/templates/site/brands/' . self::SLUG;
        (new Filesystem())->dumpFile($dir . '/services/content/contact.html.twig',
            "{% extends '@engine/services/base.html.twig' %}"
            . "{% block page %}<ul class=\"pt\">{% for i in sv_popular_tags(5) %}<li>{{ i.tag.slug(sv_locale()) }}={{ i.count }}</li>{% endfor %}</ul>"
            . "<ul class=\"one\">{% for i in sv_popular_tags(1) %}<li>{{ i.tag.slug(sv_locale()) }}</li>{% endfor %}</ul>{% endblock %}");
        try {
            $html = (string) $this->get('/contacts/')->getContent();
        } finally {
            (new Filesystem())->remove($dir);
        }
        self::assertStringContainsString('<ul class="pt"><li>big=2</li><li>small=1</li></ul>', $html);
        self::assertStringContainsString('<ul class="one"><li>big</li></ul>', $html, 'ліміт');
    }

    private function tag(string $slug, string $title): ServicePostTag
    {
        $tag = (new ServicePostTag())->setSite($this->site())->setSlugUk($slug)->setTitleUk($title);
        $this->em()->persist($tag);
        $this->em()->flush();

        return $tag;
    }

    private function post(string $slug, string $title, ?string $lead, string $desc, string $when): ServicePost
    {
        $post = (new ServicePost())->setSite($this->site())->setSlugUk($slug)->setTitleUk($title)->setDescUk($desc)
            ->setPublishedAt(new \DateTimeImmutable($when))->setActive(true);
        if ($lead !== null) {
            $post->setLeadUk($lead);
        }
        $this->em()->persist($post);
        $this->em()->flush();

        return $post;
    }

    private function repo(): ServicePostRepository
    {
        /** @var ServicePostRepository $repo */
        $repo = $this->em()->getRepository(ServicePost::class);

        return $repo;
    }

    private function get(string $path): Response
    {
        $kernel = static::$kernel ?? throw new \LogicException('bootKernel() спершу');
        $request = Request::create('https://' . $this->host . $path, 'GET', [], [], [], ['HTTP_USER_AGENT' => 'Mozilla/5.0 Chrome/120.0']);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    }

    private function site(): ServiceSite
    {
        return $this->em()->find(ServiceSite::class, $this->siteId) ?? self::fail('бренд є');
    }

    private function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);

        return $em;
    }
}

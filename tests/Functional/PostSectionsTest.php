<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AdminApi\AdminApiTokens;
use App\AdminApi\ApiScope;
use App\Entity\ServicePost;
use App\Entity\ServiceRedirect;
use App\Entity\ServiceSite;
use App\Entity\User;
use App\Tests\Support\PostSectionsKernel;
use App\Twig\ServiceSiteExtension;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Розділи статей app.post_sections (news — типовий, blog): кожен розділ — свій список, пагінація, sitemap; стаття живе
 * лише під префіксом свого розділу, під чужим — 301; розділ у адмінці, REST/MCP, студії й seed.
 * Фікстурна стаття SeoTestCase (post-<s>) — без розділу, тобто в news.
 */
final class PostSectionsTest extends SeoTestCase
{
    private const string STUDIO_TOKEN = 'ci-studio-token-sections';

    protected static function getKernelClass(): string
    {
        return PostSectionsKernel::class;
    }

    protected function setUp(): void
    {
        $_SERVER['STUDIO_API_TOKEN'] = $_ENV['STUDIO_API_TOKEN'] = self::STUDIO_TOKEN;
        putenv('STUDIO_API_TOKEN=' . self::STUDIO_TOKEN);
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        unset($_SERVER['STUDIO_API_TOKEN'], $_ENV['STUDIO_API_TOKEN']);
        putenv('STUDIO_API_TOKEN');
    }

    public function testPostOpensOnlyUnderItsSectionAndOtherPrefixRedirects(): void
    {
        $slug = $this->blogPost();

        self::assertSame(200, $this->http('GET', 'https://' . $this->apex . '/blog/' . $slug . '/')->getStatusCode());
        foreach (['https://' . $this->apex . '/news/' => '/blog/', 'https://' . $this->apex . '/ru/news/' => '/ru/blog/', 'https://' . $this->branch . '/news/' => '/blog/'] as $base => $target) {
            $r = $this->http('GET', $base . $slug . '/');
            self::assertSame(301, $r->getStatusCode(), $base);
            self::assertStringEndsWith($target . $slug . '/', (string) $r->headers->get('Location'), $base);
            $host = (string) parse_url((string) $r->headers->get('Location'), \PHP_URL_HOST);
            self::assertContains($host, ['', parse_url($base, \PHP_URL_HOST)], 'той самий хост міста');
        }
        self::assertSame(200, $this->http('GET', 'https://' . $this->apex . '/ru/blog/' . $slug . '/')->getStatusCode());
        self::assertSame(404, $this->http('GET', 'https://' . $this->apex . '/blog/nope-' . $this->s . '/')->getStatusCode());
        // фікстурна стаття без розділу — у типовому news
        self::assertSame(200, $this->http('GET', 'https://' . $this->apex . '/news/post-' . $this->s . '/')->getStatusCode());
        self::assertStringEndsWith('/news/post-' . $this->s . '/', (string) $this->http('GET', 'https://' . $this->apex . '/blog/post-' . $this->s . '/')->headers->get('Location'));
    }

    public function testEachListHoldsOnlyItsPostsAndTemplateKnowsTheSection(): void
    {
        $slug = $this->blogPost();

        $news = (string) $this->http('GET', 'https://' . $this->apex . '/news/')->getContent();
        self::assertStringContainsString('/news/post-' . $this->s . '/', $news);
        self::assertStringNotContainsString($slug, $news);
        $blog = (string) $this->http('GET', 'https://' . $this->apex . '/blog/')->getContent();
        self::assertStringContainsString('href="/blog/' . $slug . '/"', $blog);
        self::assertStringNotContainsString('post-' . $this->s . '/', $blog);
        self::assertStringContainsString('<link rel="canonical" href="https://' . $this->apex . '/blog/">', $blog);
        self::assertStringContainsString('hreflang="ru-UA" href="https://' . $this->apex . '/ru/blog/"', $blog);

        $show = (string) $this->http('GET', 'https://' . $this->apex . '/blog/' . $slug . '/')->getContent();
        self::assertStringContainsString('<link rel="canonical" href="https://' . $this->apex . '/blog/' . $slug . '/">', $show);
        self::assertStringContainsString('hreflang="ru-UA" href="https://' . $this->apex . '/ru/blog/' . $slug . '/"', $show);
        self::assertMatchesRegularExpression('~"@type":\s*"BreadcrumbList".*"item":\s*"https://' . preg_quote($this->apex, '~') . '/blog/"~s', $show, 'крихти JSON-LD — розділ статті');
    }

    public function testSitemapHasBothListsAndPostOnlyUnderItsPrefix(): void
    {
        $slug = $this->blogPost();

        $xml = (string) $this->http('GET', 'https://' . $this->apex . '/sitemap.xml')->getContent();
        self::assertStringContainsString('<loc>https://' . $this->apex . '/news/</loc>', $xml);
        self::assertStringContainsString('<loc>https://' . $this->apex . '/blog/</loc>', $xml);
        self::assertStringContainsString('<loc>https://' . $this->apex . '/blog/' . $slug . '/</loc>', $xml);
        self::assertStringNotContainsString('/news/' . $slug . '/', $xml);
        self::assertStringContainsString('<loc>https://' . $this->apex . '/news/post-' . $this->s . '/</loc>', $xml);
    }

    public function testMovingPostToAnotherSectionNeedsNoManualRedirect(): void
    {
        $this->login($this->adminHost, $this->adminEmail, $this->password);
        $form = (string) $this->http('GET', 'https://' . $this->adminHost . '/admin/service-post/' . $this->postId . '/edit')->getContent();
        self::assertStringContainsString('name="ServicePost[section]"', $form, 'вибір розділу у формі');
        // фільтр за розділом (EasyAdmin малює форму фільтрів окремим запитом; застосований фільтр видно в посиланнях списку)
        $index = (string) $this->http('GET', 'https://' . $this->adminHost . '/admin/service-post?filters[section][comparison]=%3D&filters[section][value]=blog')->getContent();
        self::assertStringContainsString('filters[section]', urldecode($index), 'фільтр за розділом');
        // колонку видно, лише коли в списку є рядки (порожній список EasyAdmin малює без шапки) — список без фільтра
        $all = (string) $this->http('GET', 'https://' . $this->adminHost . '/admin/service-post')->getContent();
        self::assertStringContainsString('data-column="section"', $all, 'колонка «Розділ»');

        $before = $this->em()->getRepository(ServiceRedirect::class)->count([]);
        $this->em()->find(ServicePost::class, $this->postId)?->setSection('blog');
        $this->em()->flush();
        $this->em()->clear();

        $old = $this->http('GET', 'https://' . $this->apex . '/news/post-' . $this->s . '/');
        self::assertSame(301, $old->getStatusCode());
        self::assertStringEndsWith('/blog/post-' . $this->s . '/', (string) $old->headers->get('Location'));
        self::assertSame(200, $this->http('GET', 'https://' . $this->apex . '/blog/post-' . $this->s . '/')->getStatusCode());
        self::assertSame($before, $this->em()->getRepository(ServiceRedirect::class)->count([]), 'правило редиректу не потрібне');
    }

    public function testSlugChangeTogetherWithSectionRedirectsFromOldAddress(): void
    {
        $post = $this->em()->find(ServicePost::class, $this->postId);
        $post?->setSection('blog')->setSlugUk('nova-' . $this->s);
        $this->em()->flush();
        $this->em()->clear();

        $r = $this->http('GET', 'https://' . $this->apex . '/news/post-' . $this->s . '/');
        self::assertSame(301, $r->getStatusCode(), 'авто-301 зі старої адреси старого розділу');
        self::assertStringEndsWith('/blog/nova-' . $this->s . '/', (string) $r->headers->get('Location'));
    }

    public function testSiteHasPostsBySection(): void
    {
        $ext = static::getContainer()->get(ServiceSiteExtension::class);
        $site = $this->em()->find(ServiceSite::class, $this->siteId);
        self::assertNotNull($site);
        self::assertFalse($ext->siteHasPosts($site, 'blog'), 'у blog ще нема статей');
        self::assertTrue($ext->siteHasPosts($site, 'news'));
        self::assertTrue($ext->siteHasBlog($site));

        $this->blogPost();
        $ext = static::getContainer()->get(ServiceSiteExtension::class);
        if ($ext instanceof \Symfony\Contracts\Service\ResetInterface) {
            $ext->reset();
        }
        self::assertTrue((static::getContainer()->get(ServiceSiteExtension::class))->siteHasPosts($this->em()->find(ServiceSite::class, $this->siteId), 'blog'));
    }

    public function testPaginationIsPerSection(): void
    {
        $em = $this->em();
        $site = $em->getReference(ServiceSite::class, $this->siteId);
        for ($i = 1; $i <= 25; ++$i) {
            $em->persist((new ServicePost())->setSite($site)->setSection('blog')->setSlugUk(sprintf('b%02d-%s', $i, $this->s))->setTitleUk('Порада ' . $i)
                ->setActive(true)->setPublishedAt(new \DateTimeImmutable(sprintf('-%d hours', 30 - $i))));
        }
        $em->flush();
        $em->clear();

        $page2 = (string) $this->http('GET', 'https://' . $this->apex . '/blog/page/2/')->getContent();
        preg_match_all('~href="/blog/b\d\d-' . $this->s . '/"~', $page2, $m);
        $slugs = array_unique($m[0]);
        self::assertCount(10, $slugs, 'на другій сторінці — 10 статей blog');
        self::assertStringNotContainsString('post-' . $this->s, $page2, 'лише статті blog');
        self::assertCount(5, array_unique(preg_match_all('~href="/blog/b\d\d-' . $this->s . '/"~', (string) $this->http('GET', 'https://' . $this->apex . '/blog/page/3/')->getContent(), $m3) ? $m3[0] : []));
        self::assertStringContainsString('<link rel="prev" href="https://' . $this->apex . '/blog/">', $page2);
        self::assertSame(404, $this->http('GET', 'https://' . $this->apex . '/news/page/2/')->getStatusCode(), 'у news одна сторінка');
    }

    public function testRestAndMcpWriteSectionAndRejectUnknown(): void
    {
        $token = $this->token();
        $r = $this->api($token, 'PATCH', '/posts/' . $this->postId, ['section' => 'blog']);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getContent());
        self::assertSame('blog', json_decode((string) $r->getContent(), true)['section'] ?? null);
        self::assertSame('blog', $this->em()->find(ServicePost::class, $this->postId)?->getSection());

        $r = $this->api($token, 'PATCH', '/posts/' . $this->postId, ['section' => 'nope']);
        self::assertSame(422, $r->getStatusCode());
        self::assertStringContainsString('section', (string) $r->getContent());

        $get = json_decode((string) $this->api($token, 'GET', '/posts/' . $this->postId)->getContent(), true);
        self::assertSame('blog', $get['section'] ?? null, 'section у читанні');

        $ok = $this->mcp($token, ['name' => 'update', 'arguments' => ['site' => $this->slug, 'kind' => 'posts', 'id' => $this->postId, 'fields' => ['section' => 'news']]]);
        self::assertFalse($ok['result']['isError'] ?? false, json_encode($ok, \JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame('news', $this->em()->find(ServicePost::class, $this->postId)?->getSection());
        $bad = $this->mcp($token, ['name' => 'update', 'arguments' => ['site' => $this->slug, 'kind' => 'posts', 'id' => $this->postId, 'fields' => ['section' => 'nope']]]);
        self::assertTrue((bool) ($bad['result']['isError'] ?? isset($bad['error'])), 'MCP: невідомий розділ — помилка');
        // MCP віддає помилку моделі текстом (isError), без HTTP-коду: перевіряємо, що це відмова саме за розділом
        self::assertStringContainsString('section', json_encode($bad, \JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame('news', $this->em()->find(ServicePost::class, $this->postId)?->getSection(), 'відмова нічого не записала');
    }

    public function testStudioDefaultsToDefaultSectionAndTakesOptionalOne(): void
    {
        $r = $this->studio('sec-1', ['slug' => 'studio-a-' . $this->s]);
        self::assertSame(201, $r->getStatusCode(), (string) $r->getContent());
        self::assertStringEndsWith('/news/studio-a-' . $this->s . '/', (string) json_decode((string) $r->getContent(), true)['url']);
        self::assertNull($this->postBySlug('studio-a-' . $this->s)?->getSection(), 'без параметра — типовий розділ');

        $r = $this->studio('sec-2', ['slug' => 'studio-b-' . $this->s, 'section' => 'blog']);
        self::assertSame(201, $r->getStatusCode(), (string) $r->getContent());
        self::assertSame('blog', $this->postBySlug('studio-b-' . $this->s)?->getSection());
        self::assertStringEndsWith('/blog/studio-b-' . $this->s . '/', (string) json_decode((string) $r->getContent(), true)['url']);

        self::assertSame(422, $this->studio('sec-3', ['slug' => 'studio-c-' . $this->s, 'section' => 'nope'])->getStatusCode());
    }

    public function testSeedTakesSection(): void
    {
        $s = $this->s;
        $yaml = sys_get_temp_dir() . "/seed-sections-$s.yaml";
        file_put_contents($yaml, <<<YAML
            site: {slug: seed-sec-$s, name: 'Seed sections', apex: seed-sec-$s.example}
            cities:
              - {slug: main, host: seed-sec-$s.example, apex: true, name_nom_uk: 'Київ'}
            posts:
              - {slug: porada-$s, title_uk: 'Порада', section: blog}
              - {slug: novyna-$s, title_uk: 'Новина'}
            YAML);
        $app = new Application(static::$kernel);
        $app->setAutoExit(false);
        try {
            self::assertSame(0, $app->run(new ArrayInput(['command' => 'app:site:seed', 'file' => $yaml]), $out = new BufferedOutput()), $out->fetch());
        } finally {
            @unlink($yaml);
        }
        $this->em()->clear();
        $site = $this->em()->getRepository(ServiceSite::class)->findOneBy(['slug' => "seed-sec-$s"]);
        self::assertSame('blog', $this->em()->getRepository(ServicePost::class)->findOneBy(['site' => $site, 'slugUk' => "porada-$s"])?->getSection());
        self::assertNull($this->em()->getRepository(ServicePost::class)->findOneBy(['site' => $site, 'slugUk' => "novyna-$s"])?->getSection());
    }

    /** Опублікована стаття розділу blog (uk і ru) — повертає slug */
    private function blogPost(): string
    {
        $slug = 'porada-' . $this->s;
        $em = $this->em();
        $em->persist((new ServicePost())->setSite($em->getReference(ServiceSite::class, $this->siteId))->setSection('blog')->setSlugUk($slug)
            ->setTitleUk('Порада')->setTitleRu('Совет')->setActive(true)->setPublishedAt(new \DateTimeImmutable('-1 hour')));
        $em->flush();
        $em->clear();

        return $slug;
    }

    private function postBySlug(string $slug): ?ServicePost
    {
        $this->em()->clear();

        return $this->em()->getRepository(ServicePost::class)->findOneBy(['site' => $this->siteId, 'slugUk' => $slug]);
    }

    private function token(): string
    {
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => $this->moderatorEmail]);

        return static::getContainer()->get(AdminApiTokens::class)->issue($user, 'ci sections', [ApiScope::ContentRead, ApiScope::ContentWrite], 1, $user)->plain;
    }

    /** @param array<string, mixed> $body */
    private function api(string $token, string $method, string $path, array $body = []): Response
    {
        return $this->handle(Request::create('https://' . $this->adminHost . '/api/admin/v1/' . $this->slug . $path, $method, [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json',
        ], $body === [] ? null : (string) json_encode($body)));
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function mcp(string $token, array $params): array
    {
        $r = $this->handle(Request::create('https://' . $this->adminHost . '/mcp', 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => $params])));

        return (array) json_decode((string) $r->getContent(), true);
    }

    /** @param array<string, mixed> $extra */
    private function studio(string $externalId, array $extra): Response
    {
        return $this->handle(Request::create('https://' . $this->apex . '/api/studio/articles/' . $externalId, 'PUT', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::STUDIO_TOKEN, 'CONTENT_TYPE' => 'application/json',
        ], (string) json_encode($extra + ['lang' => 'uk', 'group_id' => sprintf('5f0c7c1e-0000-4000-8000-%012d', crc32($externalId . $this->s)), 'title' => 'Стаття', 'body_html' => '<p>Текст.</p>'])));
    }

    private function handle(Request $request): Response
    {
        $kernel = static::$kernel ?? throw new \LogicException('bootKernel() спершу');
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $this->em()->clear();

        return $response;
    }
}

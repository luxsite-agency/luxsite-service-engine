<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceCity;
use App\Entity\ServicePost;
use App\Entity\ServiceSite;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Приймач content-studio (PUT /api/studio/articles/{id}): підпис фото з cover_credit — абзац з класом, без inline-стилю;
 * вигляд дає базовий CSS рушія (services/base.html.twig).
 */
final class StudioPhotoCreditTest extends HttpKernelTestCase
{
    private const TOKEN = 'ci-studio-token-credit';
    private const GROUP = '5f0c7c1e-0000-4000-8000-00000000c4ed';

    private string $host;
    private int $siteId;

    protected function setUp(): void
    {
        $_SERVER['STUDIO_API_TOKEN'] = $_ENV['STUDIO_API_TOKEN'] = self::TOKEN;
        putenv('STUDIO_API_TOKEN=' . self::TOKEN);
        self::bootKernel();

        $slug = 'ci-credit-' . bin2hex(random_bytes(3));
        $this->host = $slug . '.example';
        $em = $this->em();
        $site = (new ServiceSite())->setSlug($slug)->setName('CI Photo Credit')->setApexDomain($this->host);
        $em->persist($site);
        $em->persist((new ServiceCity())->setSite($site)->setHost($this->host)->setSlug('main')->setIsApex(true)->setNameNomUk('Головне'));
        $em->flush();
        $this->siteId = (int) $site->getId();
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        $site = $em->find(ServiceSite::class, $this->siteId);
        foreach ($em->getRepository(ServicePost::class)->findBy(['site' => $site]) as $post) {
            $em->remove($post);
        }
        $em->flush();
        $em->remove($site);
        $em->flush();
        unset($_SERVER['STUDIO_API_TOKEN'], $_ENV['STUDIO_API_TOKEN']);
        putenv('STUDIO_API_TOKEN');
        parent::tearDown();
    }

    public function testCreditIsSavedWithoutInlineStyle(): void
    {
        $desc = $this->savedDesc(['cover_credit' => 'Фото: Test Author, Pexels']);

        self::assertStringContainsString('<p class="post-photo-credit">Фото: Test Author, Pexels</p>', $desc);
        self::assertStringNotContainsString('style=', $desc);
    }

    public function testCreditTextIsEscaped(): void
    {
        $desc = $this->savedDesc(['cover_credit' => '<b>x</b> & y']);

        self::assertStringContainsString('<p class="post-photo-credit">&lt;b&gt;x&lt;/b&gt; &amp; y</p>', $desc);
        self::assertStringNotContainsString('style=', $desc);
    }

    public function testNoCreditNoParagraph(): void
    {
        foreach ([[], ['cover_credit' => ''], ['cover_credit' => '  ']] as $extra) {
            $desc = $this->savedDesc($extra);
            self::assertStringContainsString('<p>Текст статті.</p>', $desc);
            self::assertStringNotContainsString('post-photo-credit', $desc);
        }
    }

    public function testArticlePageStylesCreditFromEngineCss(): void
    {
        $this->savedDesc(['cover_credit' => 'Фото: Test Author, Pexels']);

        $page = $this->http('GET', 'https://' . $this->host . '/blog/photo-credit/');
        self::assertSame(Response::HTTP_OK, $page->getStatusCode());
        $html = (string) $page->getContent();
        self::assertStringContainsString('<p class="post-photo-credit">Фото: Test Author, Pexels</p>', $html);
        self::assertMatchesRegularExpression('/<style>[^<]*\.post-photo-credit\s*\{\s*font-size:\s*\.85em;\s*color:\s*#6b7280;\s*\}/', $html);
    }

    /**
     * PUT статті як зі студії → desc_uk, прочитаний з БД.
     *
     * @param array<string, mixed> $extra
     */
    private function savedDesc(array $extra): string
    {
        $kernel = static::$kernel ?? throw new \LogicException('bootKernel() спершу');
        $request = Request::create('https://' . $this->host . '/api/studio/articles/credit-1', 'PUT', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::TOKEN,
            'CONTENT_TYPE' => 'application/json',
        ], (string) json_encode($extra + [
            'lang' => 'uk', 'group_id' => self::GROUP, 'title' => 'Стаття', 'slug' => 'photo-credit', 'body_html' => '<p>Текст статті.</p>',
        ]));
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        self::assertTrue($response->isSuccessful(), (string) $response->getContent());

        $em = $this->em();
        $em->clear();
        $post = $em->getRepository(ServicePost::class)->findOneBy(['site' => $this->siteId, 'studioGroupId' => self::GROUP]);
        self::assertNotNull($post);

        return (string) $post->getDescUk();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}

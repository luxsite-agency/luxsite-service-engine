<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AdminApi\AdminApiTokens;
use App\AdminApi\ApiScope;
use App\Entity\ServiceCategory;
use App\Entity\ServiceDistrict;
use App\Entity\ServiceItem;
use App\Entity\ServicePost;
use App\Entity\User;
use App\ServiceSite\HtmlSitemap;
use App\Tests\Support\RootCatalogKernel;
use Symfony\Component\HttpFoundation\Request;

/** Один SEO-набір у записів із власною сторінкою: H1 (порожній = заголовок) і noindex категорії, послуги, статті, району */
final class RecordSeoTest extends SeoTestCase
{
    protected static function getKernelClass(): string
    {
        return RootCatalogKernel::class;
    }

    /** @return array{0: string, 1: ?string} HTML і X-Robots-Tag */
    private function page(string $path): array
    {
        $r = $this->http('GET', 'https://' . $this->apex . $path);
        self::assertSame(200, $r->getStatusCode(), $path);

        return [(string) $r->getContent(), $r->headers->get('X-Robots-Tag')];
    }

    /** @return array<string, string> шлях → заголовок запису */
    private function paths(): array
    {
        return [
            '/cat-' . $this->s . '/' => 'Категорія',
            '/cat-' . $this->s . '/item-' . $this->s . '/' => 'Послуга',
            '/blog/post-' . $this->s . '/' => 'Пост',
        ];
    }

    public function testEmptyH1IsTitleAndOwnH1Wins(): void
    {
        foreach ($this->paths() as $path => $title) {
            self::assertMatchesRegularExpression('~<h1[^>]*>\s*' . $title . '\s*</h1>~u', $this->page($path)[0], $path);
        }
        $em = $this->em();
        $em->find(ServiceCategory::class, $this->categoryId)->setH1Uk('H1 категорії');
        $em->find(ServiceItem::class, $this->itemId)->setH1Uk('H1 послуги');
        $em->find(ServicePost::class, $this->postId)->setH1Uk('H1 статті');
        $em->flush();
        $em->clear();
        foreach (array_combine(array_keys($this->paths()), ['H1 категорії', 'H1 послуги', 'H1 статті']) as $path => $h1) {
            [$html] = $this->page($path);
            self::assertMatchesRegularExpression('~<h1[^>]*>\s*' . $h1 . '\s*</h1>~u', $html, $path);
        }
    }

    public function testNoindexPostAndDistrict(): void
    {
        $post = '/blog/post-' . $this->s . '/';
        $district = '/districts/district-' . $this->s . '/';
        [, $header] = $this->page($post);
        // у debug Symfony сам додає «noindex»; «noindex, follow» ставить лише рушій
        self::assertNotSame('noindex, follow', $header);
        [$xml] = $this->page('/sitemap.xml');
        self::assertStringContainsString($post, $xml);
        self::assertStringContainsString($district, $xml);

        $em = $this->em();
        $em->find(ServicePost::class, $this->postId)->setNoindex(true);
        $em->find(ServiceDistrict::class, $this->districtId)->setNoindex(true);
        $em->flush();
        $em->clear();

        foreach ([$post, $district] as $path) {
            [$html, $header] = $this->page($path);
            self::assertSame('noindex, follow', $header, $path);
            self::assertStringContainsString('<meta name="robots" content="noindex, follow">', $html, $path);
        }
        [$xml] = $this->page('/sitemap.xml');
        self::assertStringNotContainsString($post, $xml);
        self::assertStringNotContainsString($district, $xml);

        $map = static::getContainer()->get(HtmlSitemap::class)->build($this->site(), $this->city($this->apexCityId), 'uk');
        self::assertSame([], $map['posts']);
    }

    public function testAdminApiWritesH1AndNoindex(): void
    {
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => $this->moderatorEmail]);
        $token = static::getContainer()->get(AdminApiTokens::class)->issue($user, 'ci seo', [ApiScope::ContentRead, ApiScope::ContentWrite], 1, $user)->plain;
        foreach ([
            'categories/' . $this->categoryId => ['h1_uk' => 'A'],
            'items/' . $this->itemId => ['h1_uk' => 'B'],
            'posts/' . $this->postId => ['h1_uk' => 'C', 'noindex' => true],
            'districts/' . $this->districtId => ['noindex' => true],
        ] as $path => $body) {
            $request = Request::create('https://' . $this->adminHost . '/api/admin/v1/' . $this->slug . '/' . $path, 'PATCH', server: [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json',
            ], content: (string) json_encode($body));
            $response = static::$kernel->handle($request);
            static::$kernel->terminate($request, $response);
            self::assertSame(200, $response->getStatusCode(), $path . ': ' . mb_substr((string) $response->getContent(), 0, 300));
        }
        $this->em()->clear();
        self::assertSame('C', $this->em()->find(ServicePost::class, $this->postId)->getH1Uk());
        self::assertTrue($this->em()->find(ServiceDistrict::class, $this->districtId)->isNoindex());
    }

    public function testAdminFormsHaveFields(): void
    {
        $this->login($this->adminHost, $this->adminEmail, $this->password);
        foreach ([
            'service-category/' . $this->categoryId => ['h1Uk', 'noindex'],
            'service-item/' . $this->itemId => ['h1Uk', 'noindex'],
            'service-post/' . $this->postId => ['h1Uk', 'noindex'],
            'service-district/' . $this->districtId => ['noindex'],
        ] as $path => $fields) {
            $r = $this->http('GET', 'https://' . $this->adminHost . '/admin/' . $path . '/edit');
            self::assertSame(200, $r->getStatusCode(), $path);
            foreach ($fields as $field) {
                self::assertStringContainsString('[' . $field . ']"', (string) $r->getContent(), $path . ': ' . $field);
            }
        }
    }
}

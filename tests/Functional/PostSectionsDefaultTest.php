<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServicePost;

/**
 * Без app.post_sections — один розділ з app.blog_prefix, як до розділів: розділ статті ігнорується (стаття з section,
 * записаним раніше, живе під /blog/), у формі адмінки поля розділу нема, у шаблон списку йде section з prefix blog.
 */
final class PostSectionsDefaultTest extends SeoTestCase
{
    public function testOneSectionAsBefore(): void
    {
        $this->em()->find(ServicePost::class, $this->postId)?->setSection('blog-old');
        $this->em()->flush();
        $this->em()->clear();

        self::assertSame(200, $this->http('GET', 'https://' . $this->apex . '/blog/post-' . $this->s . '/')->getStatusCode());
        self::assertStringContainsString('href="/blog/post-' . $this->s . '/"', (string) $this->http('GET', 'https://' . $this->apex . '/blog/')->getContent());
        self::assertSame(404, $this->http('GET', 'https://' . $this->apex . '/news/')->getStatusCode());

        $this->login($this->adminHost, $this->adminEmail, $this->password);
        $form = (string) $this->http('GET', 'https://' . $this->adminHost . '/admin/service-post/' . $this->postId . '/edit')->getContent();
        self::assertStringContainsString('name="ServicePost[titleUk]"', $form);
        self::assertStringNotContainsString('ServicePost[section]', $form, 'без розділів поля нема');
        $index = (string) $this->http('GET', 'https://' . $this->adminHost . '/admin/service-post')->getContent();
        self::assertStringNotContainsString('filters[section]', $index);
    }
}

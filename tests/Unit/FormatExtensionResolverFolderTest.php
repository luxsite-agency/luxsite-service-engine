<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\EventSubscriber\ServiceHostSubscriber;
use App\Imagine\FormatExtensionResolver;
use Liip\ImagineBundle\Binary\BinaryInterface;
use Liip\ImagineBundle\Imagine\Cache\Resolver\ResolverInterface;
use Liip\ImagineBundle\Imagine\Filter\FilterConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/** Адреса кешу картинок у теці міста — без теки (файли кешу лежать у корені сайту) */
final class FormatExtensionResolverFolderTest extends TestCase
{
    public function testFolderIsStrippedFromCacheUrl(): void
    {
        self::assertSame('https://site.example/media/cache/hero/a.jpg.webp', $this->resolve('/kharkiv', 'https://site.example/kharkiv/media/cache/hero/a.jpg.webp'));
    }

    public function testWithoutFolderUrlIsUnchanged(): void
    {
        self::assertSame('https://site.example/kharkiv/media/cache/hero/a.jpg', $this->resolve(null, 'https://site.example/kharkiv/media/cache/hero/a.jpg'));
        self::assertSame('https://site.example/kharkivx/media/a.jpg', $this->resolve('/kharkiv', 'https://site.example/kharkivx/media/a.jpg'));
    }

    private function resolve(?string $folder, string $innerUrl): string
    {
        $inner = new class ($innerUrl) implements ResolverInterface {
            public function __construct(private readonly string $url)
            {
            }

            public function isStored($path, $filter): bool
            {
                return true;
            }

            public function resolve($path, $filter): string
            {
                return $this->url;
            }

            public function store(BinaryInterface $binary, $path, $filter): void
            {
            }

            public function remove(array $paths, array $filters): void
            {
            }
        };
        $request = Request::create('https://site.example/');
        if ($folder !== null) {
            $request->attributes->set(ServiceHostSubscriber::ATTR_CITY_FOLDER, $folder);
        }
        $stack = new RequestStack();
        $stack->push($request);

        return (new FormatExtensionResolver($inner, new FilterConfiguration(['hero' => ['format' => 'jpg']]), $stack))->resolve('a.jpg', 'hero');
    }
}

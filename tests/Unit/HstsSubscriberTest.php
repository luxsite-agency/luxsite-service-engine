<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\EventSubscriber\HstsSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/** app.hsts — одним рядком друкованих ASCII: перенос рядка в значенні — помилка на старті, не другий заголовок */
final class HstsSubscriberTest extends TestCase
{
    public function testRejectsLineBreaks(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new HstsSubscriber("max-age=1\r\nSet-Cookie: x=1");
    }

    public function testSetsHeaderOnlyWhenConfiguredAndOnMainRequest(): void
    {
        self::assertSame('max-age=31536000; includeSubDomains; preload', $this->hsts('max-age=31536000; includeSubDomains; preload'));
        self::assertNull($this->hsts(''));
        self::assertNull($this->hsts('max-age=1', HttpKernelInterface::SUB_REQUEST), 'під-запит (фрагмент) — без заголовка');
    }

    private function hsts(string $value, int $type = HttpKernelInterface::MAIN_REQUEST): ?string
    {
        $event = new ResponseEvent($this->createStub(HttpKernelInterface::class), Request::create('https://example.org/'), $type, new Response('ok'));
        (new HstsSubscriber($value))->onResponse($event);

        return $event->getResponse()->headers->get('Strict-Transport-Security');
    }
}

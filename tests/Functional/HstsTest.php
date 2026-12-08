<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\HstsKernel;

/**
 * HSTS з паку (app.hsts, 02.12.2026): сайт, що переїжджає з краю, який слав Strict-Transport-Security, шле його й далі —
 * з відповідями рушія (HTML, 404, robots). Порожній app.hsts (за замовчуванням) — заголовка нема, як було.
 */
final class HstsTest extends SeoTestCase
{
    protected static function getKernelClass(): string
    {
        return HstsKernel::class;
    }

    public function testHstsOnHtmlAnd404(): void
    {
        foreach (['/' => 200, '/no-such-page-' . $this->s . '/' => 404] as $path => $status) {
            $r = $this->http('GET', 'https://' . $this->apex . $path);
            self::assertSame($status, $r->getStatusCode(), $path);
            self::assertSame('max-age=31536000; includeSubDomains', $r->headers->get('Strict-Transport-Security'), $path);
        }
        self::assertStringStartsWith('text/html', (string) $this->http('GET', 'https://' . $this->apex . '/')->headers->get('Content-Type'));
    }
}

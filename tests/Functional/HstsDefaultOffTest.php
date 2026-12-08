<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

/** Без app.hsts у паку — Strict-Transport-Security рушій не шле (наявні сайти не змінюються) */
final class HstsDefaultOffTest extends SeoTestCase
{
    public function testNoHstsByDefault(): void
    {
        $r = $this->http('GET', 'https://' . $this->apex . '/');
        self::assertSame(200, $r->getStatusCode());
        self::assertFalse($r->headers->has('Strict-Transport-Security'));
    }
}

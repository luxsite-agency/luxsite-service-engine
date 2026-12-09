<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\ServiceSite\FixedPages;
use PHPUnit\Framework\TestCase;

/** bin/smoke.php: 404 на вимкненому розділі (app.fixed_pages.services|districts: false) — не провал релізу; на ввімкненому — провал */
final class FixedPagesOffSectionTest extends TestCase
{
    public function testOnlyDisabledSectionIndexIsOff(): void
    {
        $off = ['services' => false, 'districts' => false];
        self::assertTrue(FixedPages::isOffSection('/services/', $off));
        self::assertTrue(FixedPages::isOffSection('/districts/', $off));
        self::assertTrue(FixedPages::isOffSection('/ru/services/', $off));

        self::assertFalse(FixedPages::isOffSection('/services/', []), 'типово розділ увімкнений — 404 є провалом');
        self::assertFalse(FixedPages::isOffSection('/services/', ['services' => true]));
        self::assertFalse(FixedPages::isOffSection('/districts/', ['districts' => '/areas/']), 'адреса — 301, а не 404');
        self::assertFalse(FixedPages::isOffSection('/services/x/', $off), 'сторінка послуги — не індекс');
        self::assertFalse(FixedPages::isOffSection('/faq/', ['faq' => false]), 'лише services і districts');
        self::assertFalse(FixedPages::isOffSection('/', $off));
    }
}

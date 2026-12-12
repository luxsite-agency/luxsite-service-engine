<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\CalcAreaBoundsKernel;
use App\Tests\Support\CalcMiniPage;

/** Міні-калькулятор бере межі площі з app.calculator.area (min 30, max 200), як і сервер, — не 10–5000 (рев'ю PR #115) */
final class CalcMiniBoundsTest extends SeoTestCase
{
    use CalcMiniPage;

    protected static function getKernelClass(): string
    {
        return CalcAreaBoundsKernel::class;
    }

    public function testMiniUsesConfiguredAreaBounds(): void
    {
        $mini = $this->calcMini();

        self::assertStringContainsString('id="calc-mini-range" min="30" max="200" step="5" value="50"', $mini);
        self::assertStringContainsString('id="calc-mini-area" value="50" min="30" max="200"', $mini);
        self::assertStringContainsString('|| 0, 30), 200)', $mini, 'оцінка обрізається тими самими межами');
        self::assertStringContainsString('<div class="calc-mini-field">', $mini, 'крок площі є');
        self::assertStringContainsString('type="submit"', $mini, 'без полів заявки міні шле заявку сам');
    }
}

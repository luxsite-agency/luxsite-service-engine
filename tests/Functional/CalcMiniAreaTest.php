<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\LeadFormsGuardKernel;
use App\Tests\Support\CalcMiniPage;

/**
 * Міні-калькулятор (_calc_mini) з app.calculator.area (рев'ю PR #115): без кроку площі міні не показує площу й рахує як
 * сервер (кількість 1); з обов'язковими полями заявки міні не шле заявку, яку сервер відхилить, а веде на повний
 * калькулятор. Межі площі й одна галочка згоди — у LeadFormsTest.
 */
final class CalcMiniAreaTest extends SeoTestCase
{
    use CalcMiniPage;

    protected static function getKernelClass(): string
    {
        return LeadFormsGuardKernel::class;
    }

    public function testMiniLeadsToFullCalculatorAndHasNoAreaStepWithoutQuantity(): void
    {
        $mini = $this->calcMini();

        self::assertStringNotContainsString('type="submit"', $mini, 'з обов\'язковими полями заявки міні не шле заявку сам');
        self::assertStringNotContainsString('name="phone"', $mini);
        self::assertMatchesRegularExpression('~<a class="calc-mini-full btn" href="/calculator-cleaning/"~', $mini, 'дія — повний калькулятор');
        self::assertStringContainsString('<div class="calc-mini-field" hidden>', $mini, 'без кроку площі поля площі не видно');
        self::assertStringContainsString('id="calc-mini-area" value="1" min="1" max="1"', $mini, 'кількість 1, як рахує сервер');
        self::assertStringNotContainsString("value + ' ' + areaOut", $mini, 'у підсумку нема «1 м²»');
    }
}

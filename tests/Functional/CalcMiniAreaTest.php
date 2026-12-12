<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceCalcType;
use App\Entity\ServiceItem;
use App\Entity\ServiceSite;
use App\Tests\Support\CalcAreaLeadFieldsKernel;
use App\Tests\Support\CalcMiniPage;

/**
 * Міні-калькулятор (_calc_mini) і повний калькулятор за площею з app.calculator.area (рев'ю PR #115): без кроку площі
 * міні не показує площу й рахує як сервер (кількість 1); з обов'язковими полями заявки міні не шле заявку, яку сервер
 * відхилить, а веде на повний калькулятор; згода в повному калькуляторі — один раз (не двічі разом із полями заявки).
 */
final class CalcMiniAreaTest extends SeoTestCase
{
    use CalcMiniPage;

    protected static function getKernelClass(): string
    {
        return CalcAreaLeadFieldsKernel::class;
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

    public function testFullCalculatorRendersConsentOnce(): void
    {
        $em = $this->em();
        $em->persist((new ServiceCalcType())->setSite($em->getReference(ServiceSite::class, $this->siteId))->setNameUk('Генеральне')->setPricePerSqm('50')->setMinPrice('1000')->setActive(true));
        $em->flush();
        $em->clear();

        $html = (string) $this->http('GET', 'https://' . $this->apex . '/calculator-cleaning/')->getContent();
        self::assertSame(1, preg_match('~<form id="calc-form".*?</form>~s', $html, $m));
        self::assertStringContainsString('name="details[route]"', $m[0]);
        self::assertSame(1, substr_count($m[0], 'name="consent"'), 'одна галочка згоди у формі калькулятора');
    }
}

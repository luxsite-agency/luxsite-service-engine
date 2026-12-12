<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\ServiceCalcType;
use App\Entity\ServiceItem;
use App\Entity\ServiceSite;

/** Для тестів на SeoTestCase: секція міні-калькулятора (_calc_mini) на сторінці послуги, прив'язаної до типу прибирання */
trait CalcMiniPage
{
    private function calcMini(): string
    {
        $em = $this->em();
        $type = (new ServiceCalcType())->setSite($em->getReference(ServiceSite::class, $this->siteId))->setNameUk('Генеральне')->setPricePerSqm('50')->setMinPrice('1000')->setActive(true);
        $em->persist($type);
        $em->find(ServiceItem::class, $this->itemId)?->setCalcType($type);
        $em->flush();
        $em->clear();

        $html = (string) $this->http('GET', 'https://' . $this->apex . '/services/item-' . $this->s . '/')->getContent();
        self::assertSame(1, preg_match('~<section class="block calc-mini" id="calc-mini">.*?</section>~s', $html, $m), 'міні-калькулятор на сторінці послуги');

        return $m[0];
    }
}

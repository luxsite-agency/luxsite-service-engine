<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\ServiceLead;
use App\ServiceSite\LeadAttribution;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

final class LeadAttributionTest extends TestCase
{
    public function testDefaultSummaryKeepsUkrainian(): void
    {
        $lead = new ServiceLead();
        self::assertSame('прямий захід', LeadAttribution::summary($lead));
        $lead->setReferrer('https://example.com/path');
        self::assertSame('перехід з example.com', LeadAttribution::summary($lead));
    }

    public function testEnglishMailSummaryTranslatesDirectAndReferral(): void
    {
        $translator = new Translator('uk');
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', __DIR__ . '/../../translations/lead_mail.en.yaml', 'en', 'lead_mail');

        $lead = new ServiceLead();
        self::assertSame('direct visit', LeadAttribution::summary($lead, $translator, 'en'));
        $lead->setReferrer('https://example.com/path');
        self::assertSame('referral from example.com', LeadAttribution::summary($lead, $translator, 'en'));
        $lead->setUtmSource('google')->setUtmMedium('cpc');
        self::assertSame('google / cpc', LeadAttribution::summary($lead, $translator, 'en'));
    }
}

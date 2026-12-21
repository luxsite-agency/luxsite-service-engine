<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\ServiceSite\LeadSpamGuard;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;

/**
 * Доповнення stage/satellites до LeadSpamGuard (20.12.2026): форма зв'язку контентного сайту без телефону (checkPhone),
 * обов'язкова мітка часу (time_required), стоп-слова (block_words) в імені, email і повідомленні.
 */
final class LeadSpamGuardSatTest extends TestCase
{
    private const NOW = 1_800_000_000;

    /** @param array<string, mixed> $config */
    private function guard(array $config = []): LeadSpamGuard
    {
        return new LeadSpamGuard($config + ['time_required' => true, 'block_words' => ['contact form', 'leadgen']], 'test-secret', new NullLogger());
    }

    /** @param array<string, string> $post */
    private function contact(LeadSpamGuard $guard, array $post, string $locale = 'en'): ?string
    {
        return $guard->blockReason(Request::create('/lead', 'POST', $post), $locale, ['name'], ['message'], self::NOW, false);
    }

    public function testHumanContactWithoutPhonePasses(): void
    {
        $g = $this->guard();
        self::assertNull($this->contact($g, ['name' => 'Ann', 'email' => 'ann@example.com', 'message' => 'Thanks for the drywall article.', '_ft' => $g->formToken(self::NOW - 30)]));
    }

    public function testPhoneRulesStillApplyToLeadForms(): void
    {
        $g = $this->guard();
        $post = ['name' => 'Ann', 'message' => 'Call me', '_ft' => $g->formToken(self::NOW - 30)];
        self::assertSame('phone:short', $g->blockReason(Request::create('/lead', 'POST', $post), 'en', now: self::NOW));
    }

    public function testMissingTimeTokenIsSpamWhenRequired(): void
    {
        self::assertSame('time-missing', $this->contact($this->guard(), ['email' => 'a@example.com', 'message' => 'Hello']));
        self::assertNull($this->contact($this->guard(['time_required' => false]), ['email' => 'a@example.com', 'message' => 'Hello']));
    }

    public function testFastSubmitIsRetryable(): void
    {
        $g = $this->guard();
        $reason = (string) $this->contact($g, ['email' => 'a@example.com', 'message' => 'Hello', '_ft' => $g->formToken(self::NOW - 1)]);
        self::assertStringStartsWith('too-fast', $reason);
        self::assertTrue(LeadSpamGuard::isRetryReason($reason));
        self::assertFalse(LeadSpamGuard::isRetryReason('time-missing'));
    }

    public function testBlockWordsInMessageAndEmail(): void
    {
        $g = $this->guard();
        $ft = $g->formToken(self::NOW - 30);
        self::assertSame('words:message', $this->contact($g, ['email' => 'a@example.com', 'message' => "I just filled in your Contact Form.", '_ft' => $ft]));
        self::assertSame('words:email', $this->contact($g, ['email' => 'hello@amazingLEADGEN.com', 'message' => 'Hi', '_ft' => $ft]));
    }
}

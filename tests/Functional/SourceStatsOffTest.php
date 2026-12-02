<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

/** Без app.source_stats у паку нічого не рахується і пункту в меню адмінки нема */
final class SourceStatsOffTest extends SeoTestCase
{
    public function testOffByDefault(): void
    {
        $this->http('GET', 'https://' . $this->apex . '/', [], ['HTTP_REFERER' => 'https://www.google.com/', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0']);
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM service_source_day WHERE site_id = ?', [$this->siteId]));

        $this->login($this->adminHost, $this->moderatorEmail, $this->password);
        $dashboard = (string) $this->http('GET', 'https://' . $this->adminHost . '/admin')->getContent();
        self::assertStringNotContainsString('Джерела трафіку', $dashboard);
    }
}

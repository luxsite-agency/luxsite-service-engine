<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\ServiceSite\Sources\SourceStats;
use App\Tests\Support\SourceStatsKernel;
use Symfony\Component\HttpFoundation\Response;

/**
 * Облік джерел (app.source_stats): переходи на сторінки сайту — денні лічильники в БД (день за часовим поясом сайту),
 * перегляд і CSV в адмінці, прибирання старих днів.
 */
final class SourceStatsTest extends SeoTestCase
{
    private const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    protected static function getKernelClass(): string
    {
        return SourceStatsKernel::class;
    }

    public function testPageViewsAreCountedBySourceDayAndPath(): void
    {
        $this->get('/', 'https://www.google.com/');
        $this->get('/', 'https://www.google.com/search?q=x');
        $this->get('/contacts/', '', 'Mozilla/5.0 AppleWebKit/537.36; compatible; ChatGPT-User/1.0; +https://openai.com/bot');
        $this->get('/?utm_source=chatgpt.com', '');
        $day = (new \DateTimeImmutable('now', new \DateTimeZone('America/New_York')))->format('Y-m-d');

        self::assertSame([
            [$day, 'fetch', 'ChatGPT', '/contacts/', 1],
            [$day, 'ref', 'ChatGPT', '/', 1],
            [$day, 'ref', 'Google', '/', 2],
        ], $this->rows());
    }

    public function testNotCounted(): void
    {
        $this->get('/', '');
        $this->get('/', 'https://' . $this->apex . '/contacts/');
        $this->get('/', 'https://www.google.com/', 'Mozilla/5.0 (compatible; Googlebot/2.1)');
        self::assertSame(404, $this->get('/no-such-page-' . $this->s . '/', 'https://www.google.com/')->getStatusCode());
        $this->get('/robots.txt', 'https://www.google.com/');
        self::assertSame([], $this->rows(), 'прямий захід, внутрішній перехід, бот, 404 і не-HTML не рахуються');
    }

    public function testAdminListsAndExportsCsvAndPruneDropsOldDays(): void
    {
        $this->get('/', 'https://www.bing.com/');
        $old = (new \DateTimeImmutable('-401 days'))->format('Y-m-d');
        $this->db()->executeStatement('INSERT INTO service_source_day (site_id, day, kind, source, path, hits) VALUES (?, ?, ?, ?, ?, ?)', [$this->siteId, $old, 'ref', 'Google', '/old/', 7]);

        $this->login($this->adminHost, $this->moderatorEmail, $this->password);
        $index = (string) $this->http('GET', 'https://' . $this->adminHost . '/admin/service-source-day')->getContent();
        self::assertStringContainsString('Джерела трафіку', $index);
        self::assertStringContainsString('Bing', $index);
        self::assertStringContainsString('Експорт CSV', $index);

        ob_start();
        $r = $this->http('GET', 'https://' . $this->adminHost . '/admin/service-source-day/export?site=' . $this->siteId . '&from=' . (new \DateTimeImmutable('-30 days'))->format('Y-m-d'));
        $r->sendContent();
        $csv = (string) ob_get_clean();
        self::assertSame(200, $r->getStatusCode());
        self::assertStringStartsWith("\xEF\xBB\xBFday;kind;source;path;hits\n", $csv);
        self::assertStringContainsString(';ref;Bing;/;1', $csv);
        self::assertStringNotContainsString('/old/', $csv, 'період from');

        self::assertSame(1, static::getContainer()->get(SourceStats::class)->prune());
        self::assertSame(['Bing'], array_column($this->rows(), 2));
    }

    private function get(string $path, string $referer, string $ua = self::BROWSER): Response
    {
        return $this->http('GET', 'https://' . $this->apex . $path, [], array_filter(['HTTP_REFERER' => $referer, 'HTTP_USER_AGENT' => $ua]));
    }

    /** @return list<array{string, string, string, string, int}> */
    private function rows(): array
    {
        return array_map(
            static fn (array $r): array => [(string) $r['day'], (string) $r['kind'], (string) $r['source'], (string) $r['path'], (int) $r['hits']],
            $this->db()->fetchAllAssociative('SELECT day, kind, source, path, hits FROM service_source_day WHERE site_id = ? ORDER BY kind, source, path', [$this->siteId]),
        );
    }
}

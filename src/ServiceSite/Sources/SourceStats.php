<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite\Sources;

use App\Entity\ServiceSite;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Облік джерел (service_source_day): +1 до лічильника дня (часовий пояс з app.source_stats.timezone), виду, джерела й
 * сторінки — один INSERT … ON DUPLICATE KEY UPDATE. Рядки, старші за app.source_stats.days, прибирає
 * app:source-stats:prune (cron). Вимкнено (app.source_stats: false) — нічого не пише.
 */
final class SourceStats
{
    public const int PATH_LENGTH = 191;

    private readonly bool $enabled;
    private readonly \DateTimeZone $timezone;
    private readonly int $days;

    /** @param bool|array{timezone?: string, days?: int} $config */
    public function __construct(
        private readonly Connection $db,
        #[Autowire('%app.source_stats%')]
        bool|array $config = false,
    ) {
        $this->enabled = $config !== false;
        $config = \is_array($config) ? $config : [];
        $this->timezone = new \DateTimeZone((string) ($config['timezone'] ?? 'UTC'));
        $this->days = max(1, (int) ($config['days'] ?? 400));
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function days(): int
    {
        return $this->days;
    }

    public function record(int $siteId, string $kind, string $source, string $path, ?\DateTimeImmutable $now = null): void
    {
        if (!$this->enabled) {
            return;
        }
        $day = ($now ?? new \DateTimeImmutable())->setTimezone($this->timezone)->format('Y-m-d');
        $this->db->executeStatement(
            'INSERT INTO service_source_day (site_id, day, kind, source, path, hits) VALUES (?, ?, ?, ?, ?, 1)
             ON DUPLICATE KEY UPDATE hits = hits + 1',
            [$siteId, $day, mb_substr($kind, 0, 8), mb_substr($source, 0, 64), mb_substr($path, 0, self::PATH_LENGTH)],
        );
    }

    /** Прибрати дні, старші за app.source_stats.days (усі сайти). @return int видалених рядків */
    public function prune(?\DateTimeImmutable $now = null): int
    {
        $edge = ($now ?? new \DateTimeImmutable())->setTimezone($this->timezone)->modify(sprintf('-%d days', $this->days))->format('Y-m-d');

        return (int) $this->db->executeStatement('DELETE FROM service_source_day WHERE day < ?', [$edge]);
    }

    /**
     * CSV сайту за період (включно): день;вид;джерело;сторінка;переходів. З BOM — Excel відкриває UTF-8 правильно.
     *
     * @param resource $out
     */
    public function export(ServiceSite $site, ?string $from, ?string $to, $out): void
    {
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['day', 'kind', 'source', 'path', 'hits'], ';', '"', '');
        $sql = 'SELECT day, kind, source, path, hits FROM service_source_day WHERE site_id = ?';
        $params = [$site->getId()];
        foreach (['>=' => $from, '<=' => $to] as $op => $value) {
            if ($value !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
                $sql .= " AND day $op ?";
                $params[] = $value;
            }
        }
        foreach ($this->db->iterateNumeric($sql . ' ORDER BY day DESC, hits DESC, source, path', $params) as $row) {
            fputcsv($out, array_map(static fn (mixed $v): string => (string) $v, $row), ';', '"', '');
        }
    }
}

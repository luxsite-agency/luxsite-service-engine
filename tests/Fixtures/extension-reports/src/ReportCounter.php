<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace Acme\Reports;

use Doctrine\DBAL\Connection;

final class ReportCounter
{
    public function __construct(private readonly Connection $db, private readonly string $title)
    {
    }

    public function title(): string
    {
        return $this->title;
    }

    public function total(): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM acme_report');
    }
}

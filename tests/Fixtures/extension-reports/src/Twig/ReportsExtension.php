<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace Acme\Reports\Twig;

use Acme\Reports\ReportCounter;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class ReportsExtension extends AbstractExtension
{
    public function __construct(private readonly ReportCounter $counter)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('reports_total', $this->counter->total(...))];
    }
}

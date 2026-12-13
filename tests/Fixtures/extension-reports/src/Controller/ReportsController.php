<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace Acme\Reports\Controller;

use Acme\Reports\ReportCounter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

final class ReportsController
{
    public function __construct(private readonly ReportCounter $counter, private readonly Environment $twig)
    {
    }

    #[Route('/admin/reports', name: 'acme_reports_index', methods: ['GET'])]
    public function index(): Response
    {
        return new Response($this->twig->render('@Reports/index.html.twig', ['title' => $this->counter->title()]));
    }
}

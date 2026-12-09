<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Command;

use App\ServiceSite\Sources\SourceStats;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:source-stats:prune', description: 'Облік джерел: прибрати дні, старші за app.source_stats.days (типово 400)')]
final class SourceStatsPruneCommand extends Command
{
    public function __construct(private readonly SourceStats $stats)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(sprintf('Облік джерел: видалено %d рядків (старіші за %d днів).', $this->stats->prune(), $this->stats->days()));

        return Command::SUCCESS;
    }
}

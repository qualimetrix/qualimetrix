<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query\Metrics;

use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotRuntime;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand(name: 'snapshot:metrics:rank', description: 'Rank subjects by a recorded metric in a fixed snapshot')]
final class SnapshotMetricsRankCommand extends MetricCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addArgument('metric', InputArgument::REQUIRED, 'Exact metric key')
            ->addOption('level', null, InputOption::VALUE_REQUIRED, 'Required: project, namespace, file, class, method or function')
            ->addOption('min', null, InputOption::VALUE_REQUIRED, 'Inclusive minimum recorded value')
            ->addOption('consumers', null, InputOption::VALUE_REQUIRED, 'Rank class declarations by distinct other consumer layers in this view')
            ->addOption('marked', null, InputOption::VALUE_REQUIRED, 'Limit class declarations to sources of marked sites in this view (excludes --consumers)');
    }

    protected function read(MetricInput $input, SnapshotRuntime $runtime): array
    {
        return $this->session->metricRank($runtime, $input->id, $input->criteria(), $input->limit);
    }
}

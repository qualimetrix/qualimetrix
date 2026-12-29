<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query\Metrics;

use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotRuntime;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;

#[AsCommand(name: 'snapshot:metrics:show', description: 'Show recorded metrics for an exact subject in a fixed snapshot')]
final class SnapshotMetricsShowCommand extends MetricCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addArgument('subject', InputArgument::REQUIRED, 'Canonical subject from a metrics report or ranking');
    }

    protected function read(MetricInput $input, SnapshotRuntime $runtime): array
    {
        return $this->session->metricShow($runtime, $input->id, $input->subject(), $input->limit);
    }
}

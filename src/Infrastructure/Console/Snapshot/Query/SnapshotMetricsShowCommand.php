<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query;

use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotRuntime;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'snapshot:metrics:show', description: 'Show recorded metrics for an exact subject in a fixed snapshot')]
final class SnapshotMetricsShowCommand extends FixedQuestionCommand
{
    protected function configure(): void
    {
        parent::configure();
        MetricInput::show($this->getDefinition());
    }

    protected function summary(InputInterface $input, OutputInterface $output, SnapshotRuntime $runtime): QueryAnswer
    {
        $question = new MetricInput($input);

        return QueryAnswer::metrics($this->session->metricShow($runtime, $question->id, $question->subject(), $question->limit));
    }
}

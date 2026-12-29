<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query\Metrics;

use Qualimetrix\Infrastructure\Console\Snapshot\Query\FixedQuestionCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\QueryAnswer;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotRuntime;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

abstract class MetricCommand extends FixedQuestionCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->getDefinition()->addOption(MetricInput::snapshotOption());
    }

    final protected function summary(InputInterface $input, OutputInterface $output, SnapshotRuntime $runtime): QueryAnswer
    {
        return MetricOutput::answer($this->read(new MetricInput($input), $runtime));
    }

    /** @return array<string,mixed> */
    abstract protected function read(MetricInput $input, SnapshotRuntime $runtime): array;
}

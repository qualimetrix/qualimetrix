<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph;

use Qualimetrix\Infrastructure\Console\Snapshot\Query\QuestionCommand;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand(name: 'snapshot:graph:edges', description: 'Show occurrences crossing two groups')]
final class SnapshotEdgesCommand extends QuestionCommand
{
    protected function question(): void
    {
        $this->addOption('from', null, InputOption::VALUE_REQUIRED, 'Source group');
        $this->addOption('to', null, InputOption::VALUE_REQUIRED, 'Target group');
        $this->addOption('view', null, InputOption::VALUE_REQUIRED, 'Named architecture view');
        $this->addOption('group-by', null, InputOption::VALUE_REQUIRED, 'Group by namespace:N instead of --view');
    }

    protected function lines(array $answer): iterable
    {
        return GraphText::edges($answer);
    }
}

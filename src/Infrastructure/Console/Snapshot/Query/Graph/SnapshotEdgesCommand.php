<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph;

use Qualimetrix\Infrastructure\Console\Snapshot\Query\QuestionCommand;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand(name: 'snapshot:graph:edges', description: 'Show links between two groups, or the matrix of all groups')]
final class SnapshotEdgesCommand extends QuestionCommand
{
    protected function question(): void
    {
        $this->addOption('from', null, InputOption::VALUE_REQUIRED, 'Source group; omit both ends for the matrix');
        $this->addOption('to', null, InputOption::VALUE_REQUIRED, 'Target group; omit both ends for the matrix');
        $this->addOption('view', null, InputOption::VALUE_REQUIRED, 'Named architecture view');
        $this->addOption('group-by', null, InputOption::VALUE_REQUIRED, 'Group by namespace:N instead of --view');
    }

    protected function lines(array $answer): iterable
    {
        return isset($answer['crossings']) ? GraphText::matrix($answer) : GraphText::edges($answer);
    }
}

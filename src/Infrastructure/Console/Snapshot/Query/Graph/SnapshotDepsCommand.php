<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph;

use Qualimetrix\Infrastructure\Console\Snapshot\Query\LinkText;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\QuestionCommand;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand(name: 'snapshot:graph:deps', description: 'Show dependencies reached from a class')]
final class SnapshotDepsCommand extends QuestionCommand
{
    protected function question(): void
    {
        $this->addArgument('class', InputArgument::REQUIRED, 'Fully qualified class name');
        $this->addOption('depth', null, InputOption::VALUE_REQUIRED, 'Maximum number of hops (default: 1)');
        $this->addOption('kind', null, InputOption::VALUE_REQUIRED, 'Dependency kind applied at every hop');
        $this->addOption('group-by', null, InputOption::VALUE_REQUIRED, 'Group by namespace:N or view:name');
    }

    protected function lines(array $answer): iterable
    {
        return LinkText::neighbors($answer, 'dependencies');
    }
}

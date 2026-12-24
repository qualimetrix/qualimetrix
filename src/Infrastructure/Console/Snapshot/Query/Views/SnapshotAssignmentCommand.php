<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query\Views;

use Qualimetrix\Infrastructure\Console\Snapshot\Query\QuestionCommand;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand(name: 'snapshot:views:assignment', description: 'Show layer assignments for one class or the whole observation')]
final class SnapshotAssignmentCommand extends QuestionCommand
{
    protected function question(): void
    {
        $this->addArgument('class', InputArgument::OPTIONAL, 'Optional fully qualified class name');
        $this->addOption('path', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Live analysis path (repeatable, also without a class)');
        $this->addOption('view', null, InputOption::VALUE_REQUIRED, 'Named architecture view');
    }

    protected function lines(array $answer): iterable
    {
        return AssignmentText::answer($answer);
    }
}

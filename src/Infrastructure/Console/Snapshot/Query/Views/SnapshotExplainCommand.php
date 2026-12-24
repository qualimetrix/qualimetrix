<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query\Views;

use Qualimetrix\Infrastructure\Console\Snapshot\Query\QuestionCommand;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand(name: 'snapshot:views:explain', description: 'Explain each layer criterion for one class')]
final class SnapshotExplainCommand extends QuestionCommand
{
    protected function question(): void
    {
        $this->addArgument('class', InputArgument::REQUIRED, 'Fully qualified class name');
        $this->addOption('view', null, InputOption::VALUE_REQUIRED, 'Named architecture view');
    }

    protected function lines(array $answer): iterable
    {
        return ExplanationText::answer($answer);
    }
}

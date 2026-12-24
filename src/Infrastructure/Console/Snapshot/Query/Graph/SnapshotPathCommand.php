<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph;

use Qualimetrix\Infrastructure\Console\Snapshot\Query\QuestionCommand;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand(name: 'snapshot:graph:path', description: 'Show shortest directed dependency paths')]
final class SnapshotPathCommand extends QuestionCommand
{
    protected function question(): void
    {
        $this->addArgument('from', InputArgument::REQUIRED, 'Starting class');
        $this->addArgument('to', InputArgument::REQUIRED, 'Destination class');
        $this->addOption('max-paths', null, InputOption::VALUE_REQUIRED, 'Maximum number of shortest paths (default: 1)');
    }

    protected function lines(array $answer): iterable
    {
        return GraphText::paths($answer);
    }
}

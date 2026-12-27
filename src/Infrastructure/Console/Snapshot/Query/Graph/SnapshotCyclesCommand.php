<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query\Graph;

use Qualimetrix\Infrastructure\Console\Snapshot\Query\QuestionCommand;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand(name: 'snapshot:graph:cycles', description: 'Show cyclic components of classes, or of groups with the links between them')]
final class SnapshotCyclesCommand extends QuestionCommand
{
    protected function question(): void
    {
        $this->addOption('level', null, InputOption::VALUE_REQUIRED, 'class, view:name or namespace:N', 'class');
        $this->addOption('propose-cut', null, InputOption::VALUE_REQUIRED, 'Propose links to remove for the cycle containing this group (view or namespace level)');
    }

    protected function lines(array $answer): iterable
    {
        return GraphText::cycles($answer);
    }
}

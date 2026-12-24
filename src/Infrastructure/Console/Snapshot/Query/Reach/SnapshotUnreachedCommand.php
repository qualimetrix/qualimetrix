<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query\Reach;

use Qualimetrix\Infrastructure\Console\Snapshot\Query\QuestionCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand(name: 'snapshot:graph:unreached', description: 'Show declarations statically unreached from configured entry points')]
final class SnapshotUnreachedCommand extends QuestionCommand
{
    protected function question(): void
    {
        $this->addOption('view', null, InputOption::VALUE_REQUIRED, 'Annotate classes with groups from this view');
        $this->addOption('max-reach-work', null, InputOption::VALUE_REQUIRED, 'Override the stored work limit for this question only');
    }

    protected function lines(array $answer): iterable
    {
        return ReachText::unreached($answer);
    }
}

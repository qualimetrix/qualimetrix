<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query\Reach;

use Qualimetrix\Infrastructure\Console\Snapshot\Query\QuestionCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand(name: 'snapshot:graph:consumers', description: 'Show static class consumers with a shortest witness per class')]
final class SnapshotConsumersCommand extends QuestionCommand
{
    protected function question(): void
    {
        $this->addArgument('class', InputArgument::REQUIRED, 'Consumed class');
        $this->addOption('by', null, InputOption::VALUE_REQUIRED, 'entry-point (default), class or view:<name>');
        $this->addOption('transitive', null, InputOption::VALUE_NONE, 'Include indirect consumers, also through interfaces the class implements');
        $this->addOption('max-reach-work', null, InputOption::VALUE_REQUIRED, 'Override the stored work limit for this question only');
    }

    protected function lines(array $answer): iterable
    {
        return ReachText::consumers($answer);
    }
}

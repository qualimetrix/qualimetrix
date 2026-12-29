<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\History;

use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotHistory;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotFailure;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotRuntime;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @phpstan-import-type Listing from SnapshotHistory
 *
 * @extends SnapshotCommand<Listing>
 */
#[AsCommand(name: 'snapshot:list', description: 'List snapshot descriptors for this project, newest publication first')]
final class SnapshotListCommand extends SnapshotCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addHistoryOptions();
        $this->setHelp($this->getHelp() . "\n\nChecks descriptors across builds without reading snapshot bodies. Skipped descriptors are counted separately from entries omitted by --limit.");
    }

    protected function summary(InputInterface $input, OutputInterface $output, SnapshotRuntime $runtime): array
    {
        $runtime->requireStorage();

        return SnapshotFailure::acquiring(static fn() => (new SnapshotHistory($runtime->files))->listing((int) $input->getOption('limit')));
    }
}

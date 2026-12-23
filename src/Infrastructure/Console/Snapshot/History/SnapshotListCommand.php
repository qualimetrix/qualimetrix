<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\History;

use Closure;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ProjectFilesInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotHistory;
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

    protected function summary(InputInterface $input, OutputInterface $output, Closure $protectInputs, ProjectFilesInterface $files): array
    {
        return (new SnapshotHistory($files))->listing((int) $input->getOption('limit'));
    }
}

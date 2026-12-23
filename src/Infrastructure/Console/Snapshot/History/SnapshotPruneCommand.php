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
 * @phpstan-import-type Outcome from SnapshotHistory
 *
 * @extends SnapshotCommand<Outcome>
 */
#[AsCommand(name: 'snapshot:prune', description: 'Keep pins and the newest five unpinned snapshots per scope in this project')]
final class SnapshotPruneCommand extends SnapshotCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addHistoryOptions();
        $this->setHelp($this->getHelp() . "\n\nPrunes across builds using checked descriptors. Reports counts only. The display limit never restricts removal.");
    }

    protected function summary(InputInterface $input, OutputInterface $output, Closure $protectInputs, ProjectFilesInterface $files): array
    {
        return (new SnapshotHistory($files))->prune();
    }
}

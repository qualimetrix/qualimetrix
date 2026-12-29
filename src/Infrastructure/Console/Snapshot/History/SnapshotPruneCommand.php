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

    protected function summary(InputInterface $input, OutputInterface $output, SnapshotRuntime $runtime): array
    {
        $runtime->requireStorage();

        return SnapshotFailure::acquiring(static fn() => (new SnapshotHistory($runtime->files))->prune());
    }
}

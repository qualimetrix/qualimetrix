<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\History;

use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotRuntime;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'snapshot:validate', description: 'Verify an exact snapshot offline, including its recorded assignments')]
final class SnapshotValidateCommand extends SnapshotCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addHistoryOptions();
        $this->addArgument('id', InputArgument::REQUIRED, 'Full snapshot ID')
            ->setHelp($this->getHelp() . "\n\nChecks internal consistency without reading current sources or refreshing history. A valid snapshot may contain incomplete analysis."
                . "\nOrdinary fixed queries trust immutable files. Validation verifies the full checksum and compares indexes with the recorded evidence.");
    }

    protected function summary(InputInterface $input, OutputInterface $output, SnapshotRuntime $runtime): array
    {
        return $this->session->validate($runtime, HistoryInput::requiredId($input));
    }
}

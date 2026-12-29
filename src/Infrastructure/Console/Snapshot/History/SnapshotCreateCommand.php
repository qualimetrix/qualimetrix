<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\History;

use Qualimetrix\Infrastructure\Console\Invocation\CommandDefinition\AnalysisReportCommandDefinition;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotRuntime;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @qmx-threshold coupling.instability 0.833334 -- This entry point binds the shared analysis option groups before requesting a recording.
 */
#[AsCommand(name: 'snapshot:create', description: 'Analyze the selected paths and save a private dependency snapshot')]
final class SnapshotCreateCommand extends SnapshotCommand
{
    protected const bool REQUIRES_ANALYSIS = true;

    protected function configure(): void
    {
        parent::configure();
        AnalysisReportCommandDefinition::addOptions($this);
        AnalysisReportCommandDefinition::addCacheOptions($this);
        AnalysisReportCommandDefinition::addWorkersOption($this);
        AnalysisReportCommandDefinition::addMemoryLimitOption($this);
        AnalysisReportCommandDefinition::addSelectionOptions($this);
        $this->addArgument('paths', InputArgument::IS_ARRAY, 'Paths to analyze (default: configured scope)')
            ->addOption('exclude', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Exclude paths by selector (repeatable)')
            ->addOption('include-generated', null, InputOption::VALUE_NONE, 'Analyze generated files')
            ->addOption('include-autoload-dev', null, InputOption::VALUE_NONE, 'Include Composer autoload-dev paths')
            ->addOption('pin', null, InputOption::VALUE_REQUIRED, 'Keep this snapshot under an immutable label');
    }

    protected function summary(InputInterface $input, OutputInterface $output, SnapshotRuntime $runtime): array
    {
        return $this->session->create($runtime, $input, $output, HistoryInput::pin($input))->summary;
    }
}

<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\History;

use Closure;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Run\Contract\Observation\RosterFreshness;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ProjectFilesInterface;
use Qualimetrix\Infrastructure\Console\Invocation\CommandDefinition\AnalysisReportCommandDefinition;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @qmx-threshold coupling.instability 0.846154 -- The command validates mutually exclusive offline and current options before choosing a read.
 */
#[AsCommand(name: 'snapshot:show', description: 'Show the current snapshot or read an exact ID offline')]
final class SnapshotShowCommand extends SnapshotCommand
{
    protected function configure(): void
    {
        parent::configure();
        AnalysisReportCommandDefinition::addOptions($this);
        AnalysisReportCommandDefinition::addCacheOptions($this);
        AnalysisReportCommandDefinition::addWorkersOption($this);
        $this->addArgument('id', InputArgument::OPTIONAL, 'Full snapshot ID for an offline read')
            ->addOption('verify', null, InputOption::VALUE_NONE, 'Hash every source when checking freshness')
            ->addOption('no-refresh', null, InputOption::VALUE_NONE, 'Refuse missing or stale snapshots without rebuilding');
    }

    protected function summary(InputInterface $input, OutputInterface $output, Closure $protectInputs, ProjectFilesInterface $files): array
    {
        $id = CommandLineSpelling::argument($input, 'id');
        if ($id === null) {
            $mode = $input->getOption('verify') === true ? RosterFreshness::Verify : RosterFreshness::Fast;

            return $this->session->create($files, $input, $output, $protectInputs, null, $mode);
        }
        foreach (['verify', 'no-refresh', 'config', 'preset', 'workers', 'no-cache'] as $name) {
            if ($input->getOption($name) !== $this->getDefinition()->getOption($name)->getDefault()) {
                throw ConfigurationRefusal::aboutCommandLineInput('--' . $name, 'A fixed snapshot cannot use live analysis options.');
            }
        }
        if (trim($id) === '') {
            throw ConfigurationRefusal::aboutCommandLineInput('id', 'Expected a full snapshot ID.');
        }

        return $this->session->show($files, $id);
    }
}

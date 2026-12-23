<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\History;

use Closure;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ProjectFilesInterface;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @qmx-threshold coupling.instability 0.818182 -- Fixed lookup binds only the offline options and uses the common response lifecycle.
 */
#[AsCommand(name: 'snapshot:show', description: 'Show a fixed snapshot by exact ID without running analysis')]
final class SnapshotShowCommand extends SnapshotCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addArgument('id', InputArgument::REQUIRED, 'Full snapshot ID returned by snapshot:create')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: text or json', 'text')
            ->addOption('cache-dir', null, InputOption::VALUE_REQUIRED, 'Private snapshot directory root (default: user cache directory)');
    }

    protected function summary(InputInterface $input, OutputInterface $output, Closure $protectInputs, ProjectFilesInterface $files): array
    {
        $id = CommandLineSpelling::requiredArgument($input, 'id');
        if (trim($id) === '') {
            throw ConfigurationRefusal::aboutCommandLineInput('id', 'Expected a full snapshot ID.');
        }

        return $this->session->show($files, $id);
    }
}

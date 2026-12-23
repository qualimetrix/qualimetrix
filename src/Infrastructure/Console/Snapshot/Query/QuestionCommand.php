<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query;

use Closure;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ProjectFilesInterface;
use Qualimetrix\Infrastructure\Console\Invocation\CommandDefinition\AnalysisReportCommandDefinition;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** @extends SnapshotCommand<QueryAnswer> */
abstract class QuestionCommand extends SnapshotCommand
{
    final protected function configure(): void
    {
        parent::configure();
        AnalysisReportCommandDefinition::addOptions($this);
        AnalysisReportCommandDefinition::addCacheOptions($this);
        AnalysisReportCommandDefinition::addWorkersOption($this);
        $this->addOption('snapshot', null, InputOption::VALUE_REQUIRED, 'Read this exact snapshot offline')
            ->addOption('verify', null, InputOption::VALUE_NONE, 'Hash every parser input')
            ->addOption('no-refresh', null, InputOption::VALUE_NONE, 'Refuse instead of refreshing');
        $this->question();
        $this->addArgument('paths', InputArgument::IS_ARRAY, 'Live analysis paths (default: configured scope)');
    }

    abstract protected function question(): void;

    final protected function summary(InputInterface $input, OutputInterface $output, Closure $protectInputs, ProjectFilesInterface $files): QueryAnswer
    {
        $id = CommandLineSpelling::option($input, 'snapshot');
        $operation = substr((string) $this->getName(), (int) strrpos((string) $this->getName(), ':') + 1);
        $arguments = QueryArguments::read($input, $this->getDefinition(), $operation, $id);
        $selection = $this->session->resolve($files, $input, $output, $protectInputs, $id);
        $answer = $selection->ask($operation, $arguments, (int) $input->getOption('limit'));
        $summary = $selection->summary;
        $age = time() - $summary['created'];
        $fields = [
            'id' => $summary['id'],
            'ageSeconds' => max(0, $age),
            'clockRegression' => $age < 0,
            'status' => $summary['status'],
        ] + array_intersect_key($summary, ['reason' => true, 'warning' => true]);

        return new QueryAnswer($fields, $answer, $summary['complete']);
    }
}

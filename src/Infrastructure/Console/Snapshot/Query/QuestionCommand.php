<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query;

use Qualimetrix\Infrastructure\Console\Invocation\CommandDefinition\AnalysisReportCommandDefinition;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotRuntime;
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

    /** @param array<string,mixed> $arguments */
    protected function validateQuestion(array $arguments): void {}

    /**
     * @param array<string,mixed> $answer
     *
     * @return iterable<string>
     */
    abstract protected function lines(array $answer): iterable;

    final protected function summary(InputInterface $input, OutputInterface $output, SnapshotRuntime $runtime): QueryAnswer
    {
        $id = CommandLineSpelling::option($input, 'snapshot');
        $operation = substr((string) $this->getName(), (int) strrpos((string) $this->getName(), ':') + 1);
        $arguments = QueryArguments::read($input, $this->getDefinition(), $operation, $id);
        $this->validateQuestion($arguments);
        $limit = (int) $input->getOption('limit');

        return $this->session->query($runtime, $input, $output, $id, function ($selection) use ($operation, $arguments, $limit): QueryAnswer {
            $question = static fn(): array => $selection->ask($operation, $arguments, $limit);

            return QueryAnswer::to($question, $selection->summary, $this->lines(...));
        });
    }
}

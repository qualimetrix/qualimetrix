<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query;

use Closure;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ProjectFilesInterface;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @extends SnapshotCommand<QueryAnswer>
 *
 * @qmx-threshold coupling.instability 0.800001 -- The command joins the two fixed operands and their completeness in one response.
 */
#[AsCommand(name: 'snapshot:diff', description: 'Compare two exact snapshots without reading the checkout')]
final class SnapshotDiffCommand extends SnapshotCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addHistoryOptions();
        $this->addArgument('before', InputArgument::REQUIRED, 'Earlier snapshot ID')
            ->addArgument('after', InputArgument::REQUIRED, 'Later snapshot ID');
    }

    protected function summary(InputInterface $input, OutputInterface $output, Closure $protectInputs, ProjectFilesInterface $files): QueryAnswer
    {
        $left = CommandLineSpelling::requiredArgument($input, 'before');
        $right = CommandLineSpelling::requiredArgument($input, 'after');
        $answer = $this->session->compare($files, $left, $right, (int) $input->getOption('limit'));
        $now = time();
        foreach (['before', 'after'] as $side) {
            $age = $now - $answer[$side]['created'];
            $answer[$side]['ageSeconds'] = max(0, $age);
            $answer[$side]['clockRegression'] = $age < 0;
        }

        return new QueryAnswer(['status' => 'fixed snapshots'], $answer, $answer['before']['complete'] === true && $answer['after']['complete'] === true);
    }
}

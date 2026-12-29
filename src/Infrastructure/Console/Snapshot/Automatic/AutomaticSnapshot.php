<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Automatic;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Run\Contract\Observation\ObservedAnalysisInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisPipelineInterface;
use Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotAnalysis;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotSession;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Open observation before runtime reset and the first manifest read. Stage only after target claim.
 *
 * @qmx-threshold coupling.instability 0.833334 -- One invocation correlates the pipeline, protected inputs and installed evidence before configuration.
 */
final readonly class AutomaticSnapshot
{
    public function __construct(
        private SnapshotAnalysis $analysis,
        private ObservedAnalysisInterface $observed,
        private AssignmentRecordsInterface $assignments,
        private ErrorStream $diagnostics,
    ) {}

    public function afterBindingFailure(InputInterface $input): void
    {
        ConsoleDiagnostics::protectHistory($input, $this->diagnostics);
    }

    public function open(InputInterface $input, AnalysisPipelineInterface $pipeline): AutomaticCheck
    {
        $inputs = new SnapshotInputs($input, $this->diagnostics->channels(), $this->analysis->registerExhaustion);
        $eligible = $pipeline === $this->observed && self::configured($input);
        $capture = $eligible && $inputs->files !== null ? $this->analysis->open($input, SnapshotSession::limits()) : null;

        return new AutomaticCheck($inputs, $capture, $this->assignments, $this->diagnostics, $eligible);
    }

    /** Installed hooks always pass their staged paths explicitly. */
    private static function configured(InputInterface $input): bool
    {
        return $input->getArgument('paths') === []
            && $input->getOption('no-snapshot') === false
            && $input->getOption('report') === null
            && $input->getOption('report-strict') === false
            && $input->getOption('baseline') === null;
    }
}

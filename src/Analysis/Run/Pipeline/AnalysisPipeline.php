<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Pipeline;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use Qualimetrix\Analysis\Finding\Contract\RuleExecutionInterface;
use Qualimetrix\Analysis\Finding\Contract\RulePublicationInterface;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\DirectiveSweepScope;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\DirectiveAudit\DirectiveAuditInterface;
use Qualimetrix\Analysis\Run\Contract\DirectiveAudit\DirectiveAuditReport;
use Qualimetrix\Analysis\Run\Contract\Movement\MovementRequest;
use Qualimetrix\Analysis\Run\Contract\Observation\ObservationRequest;
use Qualimetrix\Analysis\Run\Contract\Observation\ObservedAnalysisInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisPipelineInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisResult;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Analysis\Run\InlineDirectiveRun;
use Qualimetrix\Analysis\Run\Measurement\CollectionDemandResolver;
use Throwable;

/**
 * Main analysis pipeline orchestrator.
 *
 * Coordinates all phases of static runtime:
 * 1. Discovery - Find PHP files to analyze
 * 2. Collection - Parse files and collect metrics + dependencies (single AST traversal)
 * 3. Build dependency graph from collected dependencies
 * 4. Measurement aggregation and global reaggregation
 * 5. Computed metric evaluation
 * 6. Circular dependency preparation
 * 7. File-set inspection
 * 8. Rule execution
 */
final class AnalysisPipeline implements AnalysisPipelineInterface, DirectiveAuditInterface, ObservedAnalysisInterface
{
    private readonly RunPublication $publication;

    public function __construct(
        private readonly \Qualimetrix\Analysis\Run\Preparation\RunPreparation $preparation,
        private readonly RuleExecutionInterface $ruleExecutor,
        RulePublicationInterface $rulePublication,
        private readonly InlineDirectiveRun $inlineDirectiveRun,
        private readonly CollectionDemandResolver $demand,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        $this->publication = new RunPublication($inlineDirectiveRun, $rulePublication);
    }

    public function analyze(RunConfiguration $configuration, MetricRequirement $requirement = MetricRequirement::Required, ?MovementRequest $movement = null, ?string $explainSubject = null): AnalysisResult
    {
        $startTime = hrtime(true);
        [$prepared, $measuredScope] = $this->preparation->prepare($configuration, $this->demand->mode($requirement), $movement, explainSubject: $explainSubject);

        return $this->publication->finish($prepared, $measuredScope, $startTime, $this->logger);
    }

    /**
     * The owner survives publication because the caller still needs to compare
     * the accepted binding. If publication throws there is no caller to close it.
     *
     * @return array{AnalysisResult, RunTransfer}|null
     */
    public function analyzeObserved(RunConfiguration $configuration, MetricRequirement $requirement, ObservationRequest $request): ?array
    {
        $startTime = hrtime(true);
        $owner = RunTransfer::controller($request);
        $pair = $this->preparation->prepareForTransfer($configuration, $this->demand->mode($requirement), $owner);
        if ($pair === null) {
            return null;
        }

        try {
            [$prepared, $measuredScope] = $pair;
            $result = $this->publication->finish($prepared, $measuredScope, $startTime, $this->logger);

            return [$result, new RunTransfer($prepared, $owner, $request->maxEntries, $request->maxBytes, $result->measured)];
        } catch (Throwable $failure) {
            $owner->abort();

            throw $failure;
        }
    }

    /**
     * The audit half of {@see DirectiveAuditInterface}, which states what a
     * verdict is relative to and what it does not measure.
     *
     * Everything below is the wiring: one prepared run, both halves of the
     * question asked against it, and one list in the order an author reads a
     * tree.
     */
    public function auditDirectives(
        RunConfiguration $configuration,
        DirectiveSweepScope $sweep = DirectiveSweepScope::Narrow,
    ): DirectiveAuditReport {
        [$prepared, $measuredScope] = $this->preparation->prepare($configuration);

        // What the rules produced, and nothing assembled after them. The
        // channel a run assembles late — `annotation.unused-directive` — used
        // to be spliced in here, because a suppression aimed at it came out
        // inert while `check` showed it silencing findings. No suppression can
        // aim at it now, so the splice can no longer move a verdict; what it
        // still moved was `producedFindings`, which would then have counted a
        // channel no verdict was judged against.
        $produced = $prepared->ruleExecution->produced;

        $verdicts = $this->inlineDirectiveRun->verdicts(
            $produced,
            $prepared->ruleExecution->levelActivity,
            $prepared->subjectCoverage,
            $prepared->context,
            $this->ruleExecutor,
            $prepared->ruleExecution,
            $sweep,
        );

        return new DirectiveAuditReport(
            verdicts: $verdicts,
            coverage: $prepared->coverage,
            producedFindings: \count($produced),
            sweep: $sweep,
            projectScope: $measuredScope,
            population: $prepared->ruleExecution->population,
        );
    }

}

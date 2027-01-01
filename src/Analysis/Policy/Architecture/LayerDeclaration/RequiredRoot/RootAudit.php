<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRoots;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;

final class RootAudit
{
    private const string OWNER = ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME;

    /** @var array<string, RootAnswer> */
    private array $answers = [];
    /** @var array<string, RootAnswer> Roots with verified parser inputs awaiting assignment. */
    private array $placements = [];
    private ?string $problem = null;

    /** @param array<string, string> $pending */
    private function __construct(
        private readonly RequiredRoots $policy,
        private readonly AnalysisContext $context,
        private readonly RootWork $work,
        private readonly RootGaps $gaps,
        string $name,
        array $pending,
    ) {
        foreach ($pending as $root => $key) {
            $this->answers[$root] = new RootAnswer($key, $name, $root, $policy, $work);
        }
    }

    /**
     * @param array<string, ViewDefinition> $views
     *
     * @return list<Finding>
     */
    public static function validate(array $views, AnalysisContext $context, ?RequiredRootEvidence $evidence, ?RootWork $budget = null, int $maxGapEntries = RootGaps::MAX_ENTRIES): array
    {
        $findings = [];
        $audits = [];
        $refusal = null;
        $gaps = new RootGaps($evidence->gaps ?? [], $maxGapEntries);
        foreach ($views as $name => $view) {
            $policy = $view->declarations->requiredRoots;
            $pending = self::pending($context, $name, $policy);
            if ($pending === []) {
                continue;
            }
            $budget ??= new RootWork();
            $audit = $audits[$name] = new self($policy, $context, $budget, $gaps, $name, $pending);
            $refusal ??= $audit->inventory($evidence);
            $audit->problem = $refusal;
        }

        // A large graph cannot revoke independent directory and omission evidence in a later view.
        $placement = new RootPlacement($views, $context, $evidence, $gaps, $refusal);
        foreach ($audits as $name => $audit) {
            if ($audit->placements !== [] && $audit->problem === null) {
                $placement->judge($name, $audit->placements, $audit->work);
            }
            array_push($findings, ...$audit->publish($evidence, $audit->problem));
        }
        return $findings;
    }

    private function inventory(?RequiredRootEvidence $evidence): ?string
    {
        if ($evidence === null) {
            return 'No final evidence for this graph.';
        }
        try {
            $this->directories($evidence);
            $this->selection($evidence);
        } catch (AssignmentLimit $failure) {
            return $failure->getMessage() === '' ? 'Required root inventory could not be verified.' : $failure->getMessage();
        }
        return null;
    }

    /** @return array<string, string> Pending root => ledger key. */
    private static function pending(AnalysisContext $context, string $name, RequiredRoots $policy): array
    {
        $pending = [];
        foreach ($policy->roots as $root => $_) {
            $key = RootObligations::key($name, $root);
            if (!$context->expectsPolicy(self::OWNER, $key)) {
                $key = 'local:' . $key;
            }
            if ($context->expectsPolicy(self::OWNER, $key)) {
                $pending[$root] = $key;
            }
        }
        return $pending;
    }

    private function directories(RequiredRootEvidence $evidence): void
    {
        foreach ($this->answers as $root => $answer) {
            $this->work->assignment->record([$root]);
            $gap = $this->gaps->gap($root) ?? $evidence->incomplete;
            if ($gap !== null) {
                $answer->unknown("$root: $gap");
            } elseif (!isset($evidence->directories[$root])) {
                $answer->breach('missing', $root, 'required directory is missing');
            }
        }
        $this->descendantGaps($evidence);
    }

    private function descendantGaps(RequiredRootEvidence $evidence): void
    {
        foreach ($evidence->gaps as $path => $reason) {
            $this->work->assignment->record([$path]);
            $root = $this->policy->deepestRoot((string) $path);
            if ($root !== null && !isset($this->policy->roots[$path])) {
                ($this->answers[$root] ?? null)?->unknown("$path: $reason");
            }
        }
    }

    private function selection(RequiredRootEvidence $evidence): void
    {
        foreach ($evidence->files as $file => $state) {
            $this->work->assignment->record([$file]);
            $root = $this->policy->deepestRoot($file);
            if ($root === null || !isset($this->answers[$root]) || !$this->verified($file, $this->answers[$root])) {
                continue;
            }
            if ($state === 'analyzed') {
                $this->placements[$root] = $this->answers[$root];
            } elseif (!isset($this->policy->exceptions[$file]) && $this->context->projectScope->judgesProjectOmissions) {
                $this->answers[$root]->breach('omission', $file, "required PHP file was $state");
            }
        }
    }

    private function verified(string $file, RootAnswer $answer): bool
    {
        $gap = $this->gaps->gap($file);
        // Survey gaps have already been attributed. A lookup refusal has no survey row.
        if ($gap === RootGaps::UNKNOWN) {
            $answer->unknown("$file: $gap");
        }

        return $gap === null;
    }

    /** @return list<Finding> */
    private function publish(?RequiredRootEvidence $evidence, ?string $problem): array
    {
        $findings = [];
        foreach ($this->answers as $answer) {
            if ($this->context->projectScope->projectSourcesChanged()) {
                $answer->reasons[] = 'The invocation changed the project source selection.';
            }
            if ($problem !== null) {
                $answer->reasons[] = $problem;
            }
        }
        RootExceptionStatus::attach($this->context, $evidence, $this->policy, $this->answers);
        foreach ($this->answers as $answer) {
            $this->context->recordPolicy(self::OWNER, $answer->key, $answer->reasons, $answer->breaches, evidence: $answer->exceptions);
            array_push($findings, ...$answer->breaches);
        }
        return $findings;
    }
}

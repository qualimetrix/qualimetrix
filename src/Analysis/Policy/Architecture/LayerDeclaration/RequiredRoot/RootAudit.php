<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRoots;

final class RootAudit
{
    private const string OWNER = ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME;

    /** @var array<string, RootAnswer> */
    private array $answers = [];

    private function __construct(
        private readonly RequiredRoots $policy,
        private readonly LayerRegistry $registry,
        private readonly AnalysisContext $context,
        private readonly RootWork $work,
    ) {}

    /**
     * @param array<string, array{RequiredRoots, LayerRegistry}> $views
     *
     * @return list<Finding>
     */
    public static function validate(array $views, AnalysisContext $context, ?RequiredRootEvidence $evidence, RootWork $budget = new RootWork()): array
    {
        $findings = [];
        $index = null;
        $problem = null;
        foreach ($views as $name => [$policy, $registry]) {
            $audit = new self($policy, $registry, $context, $budget);
            $audit->activate($name);
            if ($audit->answers === []) {
                continue;
            }
            if ($evidence === null || $context->dependencyGraph === null) {
                $problem = 'No final evidence for this graph.';
            } elseif ($problem === null) {
                try {
                    $index ??= new PhysicalDeclarations($context->dependencyGraph, $evidence, $budget);
                    $audit->directories($evidence);
                    $audit->files($evidence, $index);
                } catch (AssignmentLimit) {
                    $problem = 'Required root work or memory limit reached.';
                }
            }
            array_push($findings, ...$audit->publish($evidence, $problem));
        }
        return $findings;
    }

    private function activate(string $name): void
    {
        foreach ($this->policy->roots as $root => $_) {
            $key = RootObligations::key($name, $root);
            if (!$this->context->expectsPolicy(self::OWNER, $key)) {
                $key = 'local:' . $key;
            }
            if ($this->context->expectsPolicy(self::OWNER, $key)) {
                $this->answers[$root] = new RootAnswer($key, $name, $root, $this->policy, $this->work);
            }
        }
    }

    private function directories(RequiredRootEvidence $evidence): void
    {
        foreach ($this->answers as $root => $answer) {
            $this->work->assignment->record([$root]);
            $gap = PhysicalDeclarations::gap($evidence, $root);
            if ($gap !== null) {
                $answer->unknown("$root: $gap");
            } elseif (!isset($evidence->directories[$root])) {
                $answer->breach('missing', $root, 'required directory is missing');
            }
        }
        foreach ($evidence->gaps as $path => $reason) {
            $this->work->assignment->record([$path]);
            $root = $this->policy->deepestRoot((string) $path);
            if ($root !== null && !isset($this->policy->roots[$path])) {
                ($this->answers[$root] ?? null)?->unknown("$path: $reason");
            }
        }
    }

    private function files(RequiredRootEvidence $evidence, PhysicalDeclarations $index): void
    {
        foreach ($evidence->files as $file => $state) {
            $this->work->assignment->record([$file]);
            $answer = $this->answers[$this->policy->deepestRoot($file)] ?? null;
            if ($answer === null || PhysicalDeclarations::gap($evidence, $file) !== null) {
                continue;
            }
            if ($state === 'analyzed') {
                $index->judge($this->registry, $file, $answer);
            } elseif (!isset($this->policy->exceptions[$file]) && !$this->context->projectScope->projectSourcesChanged()) {
                $answer->breach('omission', $file, "required PHP file was $state");
            }
        }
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
        foreach ($this->policy->exceptions as $file => $reason) {
            $answer = $this->answers[$this->policy->deepestRoot($file)] ?? null;
            if ($answer !== null) {
                $answer->exception($file, $reason, $this->status($file, $evidence, $answer));
            }
        }
        foreach ($this->answers as $answer) {
            $this->context->recordPolicy(self::OWNER, $answer->key, $answer->reasons, $answer->breaches, evidence: $answer->exceptions);
            array_push($findings, ...$answer->breaches);
        }
        return $findings;
    }

    private function status(string $file, ?RequiredRootEvidence $evidence, RootAnswer $answer): string
    {
        return match (true) {
            $answer->reasons !== [], $evidence === null, PhysicalDeclarations::gap($evidence, $file) !== null => 'unknown',
            \in_array($evidence->files[$file] ?? null, ['omitted', 'generated'], true) => 'active',
            !$this->context->collectionComplete, $evidence->gaps !== [] => 'unknown',
            default => 'stale',
        };
    }
}

<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Closure;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRoots;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewBinding;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Core\Symbol\SymbolPath;

final class RootAudit
{
    private const string OWNER = ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME;

    /** @var array<string, RootAnswer> */
    private array $answers = [];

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
    public static function validate(array $views, AnalysisContext $context, ?RequiredRootEvidence $evidence, ?RootWork $budget = null): array
    {
        $findings = [];
        $index = null;
        $problem = null;
        $gaps = new RootGaps($evidence->gaps ?? []);
        foreach ($views as $name => $view) {
            $policy = $view->declarations->requiredRoots;
            $pending = self::pending($context, $name, $policy);
            if ($pending === []) {
                continue;
            }
            $budget ??= new RootWork();
            $audit = new self($policy, $context, $budget, $gaps, $name, $pending);
            if ($problem === null) {
                try {
                    $index = $audit->inspect($view, $evidence, $index);
                    if ($index === null) {
                        $problem = 'No final evidence for this graph.';
                    }
                } catch (AssignmentLimit) {
                    $problem = 'Required root work or memory limit reached.';
                }
            }
            array_push($findings, ...$audit->publish($evidence, $problem));
        }
        return $findings;
    }

    private function inspect(ViewDefinition $view, ?RequiredRootEvidence $evidence, ?PhysicalDeclarations $index): ?PhysicalDeclarations
    {
        if ($evidence === null) {
            return null;
        }
        $index ??= PhysicalDeclarations::collect($this->context, $evidence, $this->work, $this->gaps);
        if ($index !== null) {
            $this->directories($evidence);
            $this->files($evidence, $index, ...ViewBinding::placement($view, $index->safe));
        }

        return $index;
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
        foreach ($evidence->gaps as $path => $reason) {
            $this->work->assignment->record([$path]);
            $root = $this->policy->deepestRoot((string) $path);
            if ($root !== null && !isset($this->policy->roots[$path])) {
                ($this->answers[$root] ?? null)?->unknown("$path: $reason");
            }
        }
    }

    /** @param Closure(SymbolPath):non-empty-list<string|null> $owners */
    private function files(RequiredRootEvidence $evidence, PhysicalDeclarations $index, Closure $owners, int $layers): void
    {
        foreach ($evidence->files as $file => $state) {
            $this->work->assignment->record([$file]);
            $answer = $this->answers[$this->policy->deepestRoot($file)] ?? null;
            if ($answer === null || $this->gaps->gap($file) !== null) {
                continue;
            }
            if ($state === 'analyzed') {
                $index->judge($owners, $layers, $file, $answer);
            } elseif (!isset($this->policy->exceptions[$file]) && $this->context->projectScope->judgesProjectOmissions) {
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
                $answer->exception($file, $reason, RootExceptionStatus::forFile($this->context, $evidence, $file, $this->gaps));
            }
        }
        foreach ($this->answers as $answer) {
            $this->context->recordPolicy(self::OWNER, $answer->key, $answer->reasons, $answer->breaches, evidence: $answer->exceptions);
            array_push($findings, ...$answer->breaches);
        }
        return $findings;
    }
}

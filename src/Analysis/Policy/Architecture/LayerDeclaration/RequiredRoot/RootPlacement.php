<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewBinding;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;

/** Reuse the declaration index across views; never retry a refused allocation. */
final class RootPlacement
{
    private ?PhysicalDeclarations $index = null;
    private ?string $problem = null;

    /** @param array<string, ViewDefinition> $views */
    public function __construct(
        private readonly array $views,
        private readonly AnalysisContext $context,
        private readonly ?RequiredRootEvidence $evidence,
        private readonly RootGaps $gaps,
    ) {}

    /** @param non-empty-array<string, RootAnswer> $pending */
    public function judge(string $name, array $pending, RootWork $work): void
    {
        if ($this->problem === null) {
            try {
                $this->index ??= PhysicalDeclarations::collect($this->context, $this->evidence, $work, $this->gaps);
                if ($this->index !== null) {
                    $this->files($name, $pending, $work, $this->index);
                    return;
                }
                $this->problem = 'No dependency graph for placement.';
            } catch (AssignmentLimit $failure) {
                $this->problem = $failure->getMessage() === '' ? 'Required root placement could not be verified.' : $failure->getMessage();
            }
        }
        foreach ($pending as $answer) {
            $answer->reasons[] = $this->problem;
        }
    }

    /** @param non-empty-array<string, RootAnswer> $pending */
    private function files(string $name, array $pending, RootWork $work, PhysicalDeclarations $index): void
    {
        $view = $this->views[$name];
        [$owners, $layers] = ViewBinding::placement($view, $index->safe, $index->evidence->supportProblem);
        foreach ($index->evidence->files as $file => $state) {
            $work->assignment->record([$file]);
            if ($state !== 'analyzed') {
                continue;
            }
            $root = $view->declarations->requiredRoots->deepestRoot($file);
            if ($root !== null && isset($pending[$root]) && $this->gaps->gap($file) === null) {
                $index->judge($owners, $layers, $file, $pending[$root]);
            }
        }
    }
}

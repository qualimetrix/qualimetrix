<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Closure;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewBinding;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;

/**
 * Reuse the declaration index across views; never retry a refused allocation.
 *
 * @phpstan-import-type Refinement from ViewBinding
 */
final class RootPlacement
{
    /** @var Refinement|null */
    private ?Closure $refinement = null;
    private int $replayed = 0;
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
        $binding = null;
        foreach ($index->evidence->files as $file => $state) {
            $work->assignment->record([$file]);
            if ($state !== 'analyzed' || !$index->hasDeclarations($file)) {
                continue;
            }
            $root = $view->declarations->requiredRoots->deepestRoot($file);
            if ($root !== null && isset($pending[$root]) && $this->gaps->gap($file) === null) {
                $binding ??= $this->bind($name, $index);
                $index->judge($binding[0], $binding[1], $file, $pending[$root], $binding[2] ?? null);
            }
        }
    }

    /** @return array{0: Closure(\Qualimetrix\Core\Symbol\SymbolPath):list<string|null>, 1: int, 2?: string} */
    private function bind(string $name, PhysicalDeclarations $index): array
    {
        $problem = $index->evidence->supportProblem;
        if ($problem === null) {
            $this->refinement ??= ViewBinding::refinement();
        }
        return ViewBinding::placement($this->views[$name], $index->safe, $this->refinement, $problem, $this->replayed);
    }
}

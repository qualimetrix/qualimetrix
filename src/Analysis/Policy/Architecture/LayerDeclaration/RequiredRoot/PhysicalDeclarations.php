<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Closure;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\UncontestedFacts;
use Qualimetrix\Core\Symbol\SymbolPath;

final readonly class PhysicalDeclarations
{
    /**
     * @param array<string, array<string, SymbolPath>> $byFile
     * @param array<string, true> $ambiguous
     */
    private function __construct(
        private RootWork $budget,
        public RequiredRootEvidence $evidence,
        private array $byFile,
        private array $ambiguous,
        public ?UncontestedFacts $safe,
    ) {}

    public static function collect(AnalysisContext $context, ?RequiredRootEvidence $evidence, RootWork $budget, RootGaps $gaps): ?self
    {
        $graph = $context->dependencyGraph;
        if ($graph === null || $evidence === null) {
            return null;
        }
        $byFile = $ambiguous = [];
        $work = $budget->assignment;
        $seen = $conflicts = [];
        foreach ($graph->getClassLikeDeclarations() as $body) {
            $path = $body->declaration;
            $file = $path->file->value();
            $work->record([$file]);
            $work->path($path->logical);
            $name = strtolower($path->logical->toString());
            if (isset($seen[$name]) || $gaps->gap($file) !== null) {
                $conflicts[$name] = true;
            }
            $seen[$name] = true;
            if (($evidence->files[$file] ?? null) === 'analyzed') {
                $id = $path->toCanonical();
                if (isset($byFile[$file][$id])) {
                    $ambiguous[$id] = true;
                }
                $byFile[$file][$id] = $body->logical->symbolPath;
            }
        }
        unset($seen);

        return new self($budget, $evidence, $byFile, $ambiguous, $conflicts === [] ? null : new UncontestedFacts($graph, $conflicts, $work));
    }

    /** @param Closure(SymbolPath):non-empty-list<string|null> $owners */
    public function judge(Closure $owners, int $layers, string $file, RootAnswer $answer): void
    {
        foreach ($this->byFile[$file] ?? [] as $id => $logical) {
            $this->budget->assignment->reserve(1 + $layers);
            $this->budget->assignment->path($logical);
            $answer->placement($file, $id, isset($this->ambiguous[$id]) ? [] : $owners($logical));
        }
    }
}

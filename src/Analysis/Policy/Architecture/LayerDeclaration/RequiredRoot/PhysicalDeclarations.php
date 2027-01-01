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
     * @param array<string, SymbolPath> $bounds Smallest proved declaration spelling per PHP identity.
     */
    private function __construct(
        private RootWork $budget,
        public RequiredRootEvidence $evidence,
        private array $byFile,
        private array $ambiguous,
        public ?UncontestedFacts $safe,
        private array $bounds,
    ) {}

    public static function collect(AnalysisContext $context, ?RequiredRootEvidence $evidence, RootWork $budget, RootGaps $gaps): ?self
    {
        $graph = $context->dependencyGraph;
        if (!isset($graph, $evidence)) {
            return null;
        }
        $byFile = $ambiguous = [];
        $work = $budget->assignment;
        $seen = $conflicts = $bounds = [];
        $supported = $evidence->supportProblem === null;
        foreach ($graph->getClassLikeDeclarations() as $body) {
            $path = $body->declaration;
            $file = $path->file->value();
            $work->record([$file]);
            $work->path($path->logical);
            if ($supported) {
                $work->growing(\count($seen));
                self::trackConflict($seen, $conflicts, $body->logical->symbolPath, $gaps, $file);
            }
            if (($evidence->files[$file] ?? null) !== 'analyzed') {
                continue;
            }
            $id = $path->toCanonical();
            if (isset($byFile[$file][$id])) {
                $ambiguous[$id] = true;
            }
            if ($supported) {
                $byFile[$file][$id] = $body->logical->symbolPath;
            } else {
                $work->growing(\count($bounds));
                $byFile[$file][$id] = $path->logical;
                self::observe($bounds, $path->logical, $gaps->gap($file));
            }
        }
        $safe = $supported ? new UncontestedFacts($graph, $conflicts, $work, $seen) : null;

        return new self($budget, $evidence, $byFile, $ambiguous, $safe, $bounds);
    }

    /**
     * @param array<string, SymbolPath> $seen
     * @param array<string, true> $conflicts
     */
    private static function trackConflict(array &$seen, array &$conflicts, SymbolPath $path, RootGaps $gaps, string $file): void
    {
        $name = strtolower($path->toString());
        if (isset($seen[$name]) || $gaps->gap($file) !== null) {
            $conflicts[$name] = true;
        }
        $seen[$name] = $path;
    }

    /** @param array<string, SymbolPath> $bounds */
    private static function observe(array &$bounds, SymbolPath $declared, ?string $gap): void
    {
        if ($gap !== null) {
            return;
        }
        $name = $declared->toString();
        $key = strtolower($name);
        if (!isset($bounds[$key]) || strcmp($name, $bounds[$key]->toString()) < 0) {
            $bounds[$key] = $declared;
        }
    }

    public function hasDeclarations(string $file): bool
    {
        return isset($this->byFile[$file]);
    }

    /** @param Closure(SymbolPath):(list<string|null>|string) $owners */
    public function judge(Closure $owners, int $layers, string $file, RootAnswer $answer, ?string $replayProblem = null): void
    {
        $problem = $replayProblem ?? $this->evidence->supportProblem;
        foreach ($this->byFile[$file] ?? [] as $id => $logical) {
            $this->budget->assignment->reserve(1 + $layers);
            $this->budget->assignment->path($logical);
            if (isset($this->ambiguous[$id])) {
                $answer->placement($file, $id, []);
                continue;
            }
            $candidate = $this->bounds === [] ? $logical : $this->bounds[strtolower($logical->toString())] ?? $logical;
            $possible = $owners($candidate);
            if (\is_string($possible)) {
                $answer->unknown($id . ': cannot bound possible ownership. ' . trim($problem . ' ' . $possible));
                continue;
            }
            $answer->placement($file, $id, $possible, $problem);
        }
    }
}

<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Closure;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\UncontestedFacts;
use Qualimetrix\Core\Symbol\SymbolPath;

final class PhysicalDeclarations
{
    /** @var array<string, array<string, SymbolPath>> */
    private array $byFile = [];
    /** @var array<string, true> */
    private array $ambiguous = [];
    public readonly ?UncontestedFacts $safe;

    public function __construct(DependencyFactsInterface $graph, RequiredRootEvidence $evidence, private readonly RootWork $budget, RootGaps $gaps)
    {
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
                if (isset($this->byFile[$file][$id])) {
                    $this->ambiguous[$id] = true;
                }
                $this->byFile[$file][$id] = $body->logical->symbolPath;
            }
        }
        $this->safe = $conflicts === [] ? null : new UncontestedFacts($graph, $conflicts, $work);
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

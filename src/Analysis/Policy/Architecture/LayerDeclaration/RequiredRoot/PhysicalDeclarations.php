<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Core\Symbol\SymbolPath;

final class PhysicalDeclarations
{
    /** @var array<string, array<string, SymbolPath>> */
    private array $byFile = [];
    /** @var array<string, true> */
    private array $ambiguous = [];
    private readonly ?UncontestedFacts $safe;
    /** @var array<int, LayerRegistry> */
    private array $registries = [];

    public function __construct(DependencyFactsInterface $graph, RequiredRootEvidence $evidence, private readonly RootWork $budget)
    {
        $work = $budget->assignment;
        $seen = $conflicts = [];
        foreach ($graph->getClassLikeDeclarations() as $body) {
            $path = $body->declaration;
            $file = $path->file->value();
            $work->record([$file]);
            $work->path($path->logical);
            $name = strtolower($path->logical->toString());
            if (isset($seen[$name]) || self::gap($evidence, $file) !== null) {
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
        $this->safe = $conflicts === [] ? null : new UncontestedFacts($graph, $conflicts, $budget);
    }

    public static function gap(RequiredRootEvidence $evidence, string $path): ?string
    {
        while (!isset($evidence->gaps[$path])) {
            $slash = strrpos($path, '/');
            if ($slash === false) {
                return $evidence->gaps['.'] ?? null;
            }
            $path = substr($path, 0, $slash);
        }
        return $evidence->gaps[$path];
    }

    public function judge(LayerRegistry $registry, string $file, RootAnswer $answer): void
    {
        foreach ($this->byFile[$file] ?? [] as $id => $logical) {
            $answer->placement($file, $id, isset($this->ambiguous[$id]) ? [] : $this->owners($registry, $logical));
        }
    }

    /** @return non-empty-list<string|null> */
    private function owners(LayerRegistry $registry, SymbolPath $logical): array
    {
        $this->budget->assignment->reserve(1 + \count($registry->definitions()));
        $this->budget->assignment->path($logical);
        if ($this->safe !== null && $this->safe->affects($logical)) {
            $registry = $this->registries[spl_object_id($registry)] ??= $this->safe->registry($registry);
        }
        return $registry->possibleOwners($logical);
    }
}

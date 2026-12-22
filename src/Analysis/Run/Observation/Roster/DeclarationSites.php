<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation\Roster;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;
use Qualimetrix\Analysis\Run\Observation\Admission\ObservationBudget;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolInfo;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Core\Symbol\SymbolType;

final readonly class DeclarationSites
{
    public function __construct(private ObservationBudget $budget) {}

    /**
     * @param iterable<SymbolInfo> $subjects
     * @param array<string, true> $sources
     *
     * @return array<string, int>|null
     */
    public function join(GraphInputEvidence $graph, iterable $subjects, array $sources): ?array
    {
        $declarations = $this->index($graph, $sources);
        if ($declarations === null || !$this->occurrencesMatch($graph, $declarations)) {
            return null;
        }

        return $this->lines($subjects, $declarations);
    }

    /**
     * @param array<string, true> $sources
     *
     * @return array<string, DeclarationPath>|null
     */
    private function index(GraphInputEvidence $graph, array $sources): ?array
    {
        $declarations = [];
        foreach ($graph->declarations as $class) {
            $path = $class->declaration;
            if (!isset($sources[$path->file->value()]) || !self::sameClass($path->logical, $class->logical)) {
                return null;
            }
            $key = $this->key($path);
            if ($key === null || isset($declarations[$key])) {
                return null;
            }
            $declarations[$key] = $path;
        }

        return $declarations;
    }

    /** @param array<string, DeclarationPath> $declarations */
    private function occurrencesMatch(GraphInputEvidence $graph, array $declarations): bool
    {
        foreach ($graph->dependencies as $edge) {
            $path = $edge->source;
            if (!$this->matches($path, $declarations) || !self::sameClass($path->logical, $edge->sourceLogical())
                || $edge->location->file()?->value() !== $path->file->value() || ($edge->location->line() ?? 0) < 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param iterable<SymbolInfo> $subjects
     * @param array<string, DeclarationPath> $declarations
     *
     * @return array<string, int>|null
     */
    private function lines(iterable $subjects, array $declarations): ?array
    {
        $lines = [];
        foreach ($subjects as $info) {
            $key = $this->siteKey($info, $declarations);
            if ($key === null || isset($lines[$key]) || $info->line === null || $info->line < 1) {
                return null;
            }
            $lines[$key] = $info->line;
        }

        return \count($lines) === \count($declarations) ? $lines : null;
    }

    /** @param array<string, DeclarationPath> $declarations */
    private function siteKey(SymbolInfo $info, array $declarations): ?string
    {
        $path = $info->subject?->declarationPath();
        if ($path === null || $info->file?->value() !== $path->file->value()
            || !self::sameClass($path->logical, $info->symbolPath) || !$this->matches($path, $declarations)) {
            return null;
        }

        return $info->subject->toCanonical();
    }

    /** @param array<string, DeclarationPath> $declarations */
    private function matches(DeclarationPath $path, array $declarations): bool
    {
        if ($path->logical->getType() !== SymbolType::Class_) {
            return false;
        }
        $key = $this->key($path);
        $expected = $key === null ? null : ($declarations[$key] ?? null);

        return $expected !== null && $expected->ordinal->value === $path->ordinal->value
            && $expected->file->value() === $path->file->value() && self::sameClass($expected->logical, $path->logical);
    }

    private function key(DeclarationPath $path): ?string
    {
        return $this->budget->canonicalKey($path->logical->namespace, $path->logical->type, $path->file->value())
            ? $path->toCanonical() : null;
    }

    private static function sameClass(SymbolPath $left, SymbolPath|LogicalClassPath $right): bool
    {
        if ($right instanceof LogicalClassPath) {
            $right = $right->symbolPath;
        }

        return $left->getType() === SymbolType::Class_ && $right->getType() === SymbolType::Class_
            && $left->namespace === $right->namespace && $left->type === $right->type;
    }
}

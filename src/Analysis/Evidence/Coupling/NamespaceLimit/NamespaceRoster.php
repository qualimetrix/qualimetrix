<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\NamespaceTree;

/** Reconcile the exact declaration index with graph facts, independently of aggregate rows. */
final readonly class NamespaceRoster
{
    /** @var array<string, array{types: int, classes: int}> */
    public array $counts;
    /** @var list<string> */
    public array $spellings;
    public bool $complete;

    public function __construct(MetricRepositoryInterface $metrics, ?NamespaceTree $tree, ?DependencyGraphInterface $graph)
    {
        $canonical = self::spellings($tree);
        $facts = self::classes($graph);
        $counts = [];
        $spellings = [];
        $complete = $graph !== null && $tree !== null;
        foreach ($metrics->allClassDeclarations() as $info) {
            $key = $info->subject?->toCanonical();
            $fact = $facts[$key] ?? null;
            unset($facts[$key]);
            $complete = $complete && $fact !== null;
            $raw = $info->symbolPath->namespace ?? '';
            $spellings[$raw] = true;
            $name = self::name($canonical, $raw);
            $counts[$name] ??= ['types' => 0, 'classes' => 0];
            ++$counts[$name]['types'];
            $counts[$name]['classes'] += (int) $fact;
        }
        $this->counts = $counts;
        $this->spellings = array_keys($spellings);
        $this->complete = $complete && $facts === [];
    }

    /** @param array<string, string> $canonical */
    private static function name(array $canonical, string $raw): string
    {
        return $canonical[strtolower($raw)] ?? $raw;
    }

    /** @return array<string, string> */
    private static function spellings(?NamespaceTree $tree): array
    {
        $canonical = [];
        foreach ($tree?->getAllNamespaces() ?? [] as $name) {
            $canonical[strtolower($name)] = $name;
        }
        return $canonical;
    }

    /** @return array<string, bool> */
    private static function classes(?DependencyGraphInterface $graph): array
    {
        $facts = [];
        foreach ($graph?->getClassLikeDeclarations() ?? [] as $fact) {
            $facts[$fact->declaration->toCanonical()] = $fact->isClass();
        }
        return $facts;
    }
}

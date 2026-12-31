<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;

/** Reconcile the exact declaration index with graph facts, independently of aggregate rows. */
final readonly class NamespaceRoster
{
    /** @var array<string, array{types: int, classes: int}> */
    public array $counts;
    /** @var array<string, string> Observed spelling to canonical namespace with own types. */
    private array $spellings;
    public bool $complete;

    public function __construct(MetricRepositoryInterface $metrics, ?DependencyGraphInterface $graph)
    {
        $canonical = self::spellings($metrics);
        $facts = self::classes($graph);
        $counts = [];
        $complete = $graph !== null;
        foreach ($metrics->allClassDeclarations() as $info) {
            $key = $info->subject?->toCanonical();
            $fact = $facts[$key] ?? null;
            unset($facts[$key]);
            $complete = $complete && $fact !== null;
            $raw = $info->symbolPath->namespace ?? '';
            $name = $canonical[$raw] ?? $raw;
            $counts[$name] ??= ['types' => 0, 'classes' => 0];
            ++$counts[$name]['types'];
            $counts[$name]['classes'] += (int) $fact;
        }
        $this->counts = $counts;
        $this->spellings = array_filter($canonical, static fn(string $name): bool => isset($counts[$name]));
        $this->complete = $complete && $facts === [];
    }

    public function canonicalMatch(NamespaceLimit $limit): ?string
    {
        foreach ($this->spellings as $spelling => $canonical) {
            if ($limit->pattern->matches($spelling)) {
                return $canonical;
            }
        }

        return null;
    }

    /** @return array<string, string> */
    private static function spellings(MetricRepositoryInterface $metrics): array
    {
        $canonical = [];
        // A function may decide the canonical spelling. Synthetic tree parents cannot.
        foreach ($metrics->mixedSpellings() as $group) {
            if ($group->kind === 'namespace') {
                foreach ($group->spellings as $name) {
                    $canonical[$name] = $group->canonical;
                }
            }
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

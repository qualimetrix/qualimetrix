<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach;

use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Query\OccurrenceSite;
use Qualimetrix\Analysis\Evidence\DependencyModel\Reach\Adjacency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Reach\BreadthFirst;
use Qualimetrix\Analysis\Evidence\DependencyModel\Reach\DemandedTypes;
use Qualimetrix\Analysis\Evidence\DependencyModel\Reach\Hop;

/** Ordered adjacency shared by independent operations over the same graph. */
final class ReachIndex
{
    private Adjacency $graph;
    private readonly int $indexCost;

    public function __construct(DependencyFactsInterface $facts, private ReachWork $budget)
    {
        $outgoing = [];
        $cost = 0;
        foreach ($facts->getClassLikeDeclarations() as $fact) {
            $budget->charge();
            ++$cost;
            $outgoing[$fact->logical->symbolPath->toString()] = [];
        }
        foreach ($facts->getAllDependencies() as $edge) {
            $budget->charge();
            ++$cost;
            $from = $edge->sourceLogical()->toString();
            if (!isset($outgoing[$from])) {
                throw new InvalidArgumentException('Reach requires declared dependency sources.');
            }
            $outgoing[$from][] = $edge;
        }
        $this->indexCost = $cost;
        $this->graph = Adjacency::ofDependencies(self::order($outgoing));
    }

    /**
     * Also continue from a type someone asks for to its declared subtypes. An
     * external type leads nowhere: one mention of a framework interface would
     * otherwise reach every class filling that role.
     */
    public function throughImplementations(): self
    {
        $index = clone $this;
        $index->graph = DemandedTypes::expand($this->graph, $this->budget);

        return $index;
    }

    /** Charge the same physical input cost without sorting it again or rebinding earlier trees. */
    public function forOperation(ReachWork $budget): self
    {
        $budget->charge($this->indexCost);
        $index = clone $this;
        $index->budget = $budget;

        return $index;
    }

    /**
     * @param array<string, list<Dependency>> $adjacency
     *
     * @return array<string, list<Dependency>>
     */
    private static function order(array $adjacency): array
    {
        ksort($adjacency, \SORT_STRING);
        foreach ($adjacency as &$edges) {
            if (\count($edges) > 1) {
                usort($edges, static function (Dependency $a, Dependency $b): int {
                    $order = strcmp($a->targetLogical()->toString(), $b->targetLogical()->toString());

                    return $order === 0 ? self::compareSites($a, $b) : $order;
                });
            }
        }

        return $adjacency;
    }

    public static function compareSites(Dependency $a, Dependency $b): int
    {
        $order = OccurrenceSite::compare($a, $b);
        if ($order !== 0) {
            return $order;
        }

        return [
            $a->source->toCanonical(), $a->shape->value ?? '', $a->attributeSite->value ?? '',
            $a->describesNestedAnonymousClass, $a->interfaceExtends,
        ] <=> [
            $b->source->toCanonical(), $b->shape->value ?? '', $b->attributeSite->value ?? '',
            $b->describesNestedAnonymousClass, $b->interfaceExtends,
        ];
    }

    /**
     * Use canonical graph spellings (SymbolPath::toString). The filter must be stable
     * and see opaque vertices: pass them only to ReachTree::reaches().
     * Reverse roots may be terminal targets resolved by a graph question.
     *
     * @param iterable<string> $roots
     * @param (callable(string): bool)|null $admitNode
     * @param 'forward'|'reverse' $direction
     */
    public function multiSourceReach(
        iterable $roots,
        ?callable $admitNode = null,
        string $direction = 'forward',
        ?int $depth = null,
    ): ReachTree {
        if (!\in_array($direction, ['forward', 'reverse'], true) || ($depth !== null && $depth < 0)) {
            throw new InvalidArgumentException('Invalid reach direction or depth.');
        }
        $search = new BreadthFirst($this->budget, $direction, $admitNode);
        foreach ($roots as $root) {
            if ($direction === 'forward' && !isset($this->graph->outgoing[$root])) {
                throw new InvalidArgumentException('Forward reach requires declared roots.');
            }
            $search->seed($root);
            $demanded = Hop::demanded($root);
            if ($direction === 'reverse' && isset($this->graph->outgoing[$demanded])) {
                $search->seed($demanded);
            }
        }

        return $search->walk($this->graph, $depth);
    }
}

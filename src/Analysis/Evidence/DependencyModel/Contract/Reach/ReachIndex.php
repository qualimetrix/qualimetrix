<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach;

use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Query\OccurrenceSite;
use Qualimetrix\Analysis\Evidence\DependencyModel\Reach\BreadthFirst;

/**
 * Ordered adjacency shared by independent operations over the same graph.
 *
 * @qmx-threshold health.cohesion 40.0 -- Ordering is independent of budget renewal; searches share the read-only adjacency through a shallow copy.
 */
final class ReachIndex
{
    /** @var array<string, list<Dependency>> */
    private readonly array $outgoing;

    /** @var array<string, list<Dependency>> */
    private readonly array $incoming;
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
        $this->incoming = self::order($outgoing);
        $this->outgoing = $outgoing;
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
     * Source order also gives each incoming list its forward site order.
     *
     * @param array<string, list<Dependency>> $adjacency
     *
     * @return array<string, list<Dependency>>
     */
    private static function order(array &$adjacency): array
    {
        ksort($adjacency, \SORT_STRING);
        $incoming = [];
        foreach ($adjacency as &$edges) {
            if (\count($edges) > 1) {
                usort($edges, static function (Dependency $a, Dependency $b): int {
                    $order = strcmp($a->targetLogical()->toString(), $b->targetLogical()->toString());

                    return $order === 0 ? self::compareSites($a, $b) : $order;
                });
            }
            foreach ($edges as $edge) {
                $incoming[$edge->targetLogical()->toString()][] = $edge;
            }
        }

        return $incoming;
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
     * Use canonical graph spellings (SymbolPath::toString). Both filters must be stable.
     * Reverse roots may be terminal targets resolved by a graph question.
     *
     * @param iterable<string> $roots
     * @param (callable(string): bool)|null $admitNode
     * @param (callable(Dependency): bool)|null $admitEdge
     * @param 'forward'|'reverse' $direction
     */
    public function multiSourceReach(
        iterable $roots,
        ?callable $admitNode = null,
        ?callable $admitEdge = null,
        string $direction = 'forward',
        ?int $depth = null,
    ): ReachTree {
        if (!\in_array($direction, ['forward', 'reverse'], true) || ($depth !== null && $depth < 0)) {
            throw new InvalidArgumentException('Invalid reach direction or depth.');
        }
        $search = new BreadthFirst($this->budget, $direction, $admitNode, $admitEdge);
        foreach ($roots as $root) {
            if ($direction === 'forward' && !isset($this->outgoing[$root])) {
                throw new InvalidArgumentException('Forward reach requires declared roots.');
            }
            $search->seed($root);
        }

        return $search->walk($this->outgoing, $this->incoming, $depth);
    }
}
